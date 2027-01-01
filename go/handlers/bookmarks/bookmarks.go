package bookmarks

import (
	"cmp"
	"context"
	"slices"
	"strconv"
	"strings"

	"go.laravel.com/auth"
	"go.laravel.com/broadcast"
	"go.laravel.com/db"
	"go.laravel.com/event"
	"go.laravel.com/model"
	"go.laravel.com/pagination"
	"go.laravel.com/search"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"

	"app/actions"
	"app/events"
	"app/models"
	"app/services"
	"app/support/pagemeta"
)

const maxTags = 10

type Filters struct {
	Q        string `json:"q"`
	Tag      string `json:"tag"`
	Favorite string `json:"favorite"`
	Limit    int    `json:"limit"`
	// Cursor is a search's next page number; a plain list reads its cursor through r.Page.
	Cursor string `json:"cursor"`
}

func (f *Filters) Rules() validation.Rules {
	return validation.For(f,
		rule.Field(&f.Q, rule.Max(200)),
		rule.Field(&f.Tag, rule.Max(30)),
		rule.Field(&f.Favorite, rule.In("", "1", "true")),
		rule.Field(&f.Limit, rule.Min(0), rule.Max(100)),
	)
}

type NewBookmark struct {
	URL         string                        `json:"url"`
	Title       *string                       `json:"title"`
	Description validation.Sometimes[*string] `json:"description"`
	FaviconURL  validation.Sometimes[*string] `json:"faviconUrl"`
	Tags        []*string                     `json:"tags"`
	IsFavorite  bool                          `json:"isFavorite"`
}

func (f *NewBookmark) Rules() validation.Rules {
	return validation.For(f,
		rule.Field(&f.URL, urlRules...),
		rule.Field(&f.Title, rule.Max(500).Message("제목은 500자 이하로 입력해주세요")),
		rule.Field(&f.Description, rule.Max(500).Message("설명은 500자 이하로 입력해주세요")),
		rule.Field(&f.FaviconURL, faviconRules...),
		rule.Field(&f.Tags, rule.Each(tagRule)),
	)
}

// EditedBookmark: a field left out stays as it is, a field sent as null is cleared...
type EditedBookmark struct {
	URL         validation.Sometimes[string]    `json:"url"`
	Title       validation.Sometimes[string]    `json:"title"`
	Description validation.Sometimes[*string]   `json:"description"`
	FaviconURL  validation.Sometimes[*string]   `json:"faviconUrl"`
	Tags        validation.Sometimes[[]*string] `json:"tags"`
	IsFavorite  validation.Sometimes[bool]      `json:"isFavorite"`
	IsPublic    validation.Sometimes[bool]      `json:"isPublic"`
}

func (f *EditedBookmark) Rules() validation.Rules {
	return validation.For(f,
		rule.Field(&f.URL, urlRules...),
		rule.Field(&f.Title,
			rule.Required.Message("제목을 입력해주세요"),
			rule.Max(500).Message("제목은 500자 이하로 입력해주세요"),
		),
		rule.Field(&f.Description, rule.Max(500).Message("설명은 500자 이하로 입력해주세요")),
		rule.Field(&f.FaviconURL, faviconRules...),
		rule.Field(&f.Tags, rule.Each(tagRule)),
	)
}

var (
	urlRules = []validation.Rule{
		rule.Required.Message("URL을 입력해주세요"),
		rule.Max(2048).Message("URL이 너무 깁니다"),
		rule.URLSchemes("http", "https").Message("http(s) URL을 입력해주세요"),
	}
	faviconRules = []validation.Rule{
		rule.Max(2048).Message("파비콘 URL이 올바르지 않습니다"),
		rule.URLSchemes("http", "https").Message("파비콘 URL이 올바르지 않습니다"),
	}
	tagRule = rule.Max(30).Message("태그는 30자 이하로 입력해주세요")
)

func Index(r *web.Request) *web.Response {
	filters, err := r.Query[Filters]()
	if err != nil {
		return web.Fail(err)
	}

	user := models.CurrentUser(r)
	if q := strings.TrimSpace(filters.Q); q != "" {
		return searched(r, user, q, filters)
	}

	query := model.Query[models.Bookmark]().Where("user_id", "=", user.ID)
	if tag := strings.ToLower(strings.TrimSpace(filters.Tag)); tag != "" {
		query = query.HasWhere("tags", func(q *model.Builder[models.Tag]) *model.Builder[models.Tag] {
			return q.Where("name", "=", tag)
		})
	}
	if filters.Favorite != "" {
		query = query.Where("is_favorite", "=", true)
	}

	total, err := query.Count(r)
	if err != nil {
		return web.Fail(err)
	}

	// Newest first; the id breaks ties between bookmarks saved in the same instant...
	page, err := query.With("tags").Latest("created_at").OrderByDesc("id").CursorPaginate(r, r.Page(cmp.Or(filters.Limit, 24)))
	if err != nil {
		return web.Fail(err)
	}

	items := make([]models.BookmarkResource, 0, len(page.Items()))
	for _, bookmark := range page.Items() {
		items = append(items, bookmark.Resource())
	}
	var nextCursor *string
	if next := page.NextCursor(); !next.IsZero() {
		nextCursor = new(next.String())
	}

	return web.JSON(map[string]any{"items": items, "total": total, "nextCursor": nextCursor})
}

// searched answers a search box query from the search engine, best match first. Its cursor is the
// next page number: the engine ranks by relevance, so there is no date to continue from.
func searched(r *web.Request, user *models.User, q string, filters Filters) *web.Response {
	page, _ := strconv.Atoi(filters.Cursor)
	query := search.Query[models.Bookmark](q).
		WhereEq("user_id", user.ID).
		WhereEqIf(filters.Favorite != "", "is_favorite", true)

	// The index holds no tags: the tag's bookmarks come from the database.
	if tag := strings.ToLower(strings.TrimSpace(filters.Tag)); tag != "" {
		ids, err := model.Query[models.Bookmark]().
			Where("user_id", "=", user.ID).
			HasWhere("tags", func(q *model.Builder[models.Tag]) *model.Builder[models.Tag] {
				return q.Where("name", "=", tag)
			}).
			Pluck[int64](r, "id")
		if err != nil {
			return web.Fail(err)
		}
		query = query.WhereIn("id", ids)
	}

	results, err := query.With("tags").Paginate(r, pagination.Page{Number: max(page, 1), Size: cmp.Or(filters.Limit, 24)})
	if err != nil {
		return web.Fail(err)
	}

	items := make([]models.BookmarkResource, 0, len(results.Items()))
	for _, bookmark := range results.Items() {
		items = append(items, bookmark.Resource())
	}
	var nextCursor *string
	if results.HasMorePages() {
		nextCursor = new(strconv.Itoa(results.CurrentPage() + 1))
	}

	return web.JSON(map[string]any{"items": items, "total": results.Total(), "nextCursor": nextCursor})
}

func Show(r *web.Request) *web.Response {
	bookmark, err := owned(r)
	if err != nil {
		return web.Fail(err)
	}

	return resource(r, bookmark.ID, false)
}

func Store(r *web.Request) *web.Response {
	form, err := r.Validate[NewBookmark]()
	if err != nil {
		return web.Fail(err)
	}
	tags, invalid := checkedTags(form.Tags)
	if invalid != nil {
		return invalid
	}

	user := models.CurrentUser(r)
	bookmark := models.Bookmark{UserID: user.ID, URL: form.URL, Title: form.URL, IsFavorite: form.IsFavorite}
	bookmark.Description, _ = form.Description.Get()
	bookmark.FaviconURL, _ = form.FaviconURL.Get()

	// No title: ask the page. A field the user sent, even as null, wins over the page...
	if form.Title != nil {
		bookmark.Title = *form.Title
	} else if meta, err := pagemeta.Read(r, services.From(r).Fetcher, form.URL); err == nil {
		if meta.Title != nil {
			bookmark.Title = *meta.Title
		}
		if _, sent := form.Description.Get(); !sent {
			bookmark.Description = meta.Description
		}
		if _, sent := form.FaviconURL.Get(); !sent {
			bookmark.FaviconURL = meta.FaviconURL
		}
	}

	err = db.Transaction(r, func(ctx context.Context) error {
		if err := model.Create(ctx, &bookmark); err != nil {
			return err
		}
		if err := syncTags(ctx, user.ID, &bookmark, tags); err != nil {
			return err
		}
		if err := event.Dispatch(ctx, events.BookmarkPageChanged{Bookmark: bookmark}); err != nil {
			return err
		}

		// ToOthers: the tab that sent the request already shows the change.
		return event.Dispatch(broadcast.ToOthers(ctx), events.BookmarkSaved{BookmarkID: bookmark.ID, UserID: user.ID})
	})
	if err != nil {
		return web.Fail(err)
	}

	return resource(r, bookmark.ID, true)
}

func Update(r *web.Request) *web.Response {
	bookmark, err := owned(r)
	if err != nil {
		return web.Fail(err)
	}
	form, err := r.Validate[EditedBookmark]()
	if err != nil {
		return web.Fail(err)
	}
	oldURL := bookmark.URL
	names, sentTags := form.Tags.Get()
	tags, invalid := checkedTags(names)
	if invalid != nil {
		return invalid
	}

	err = db.Transaction(r, func(ctx context.Context) error {
		err := model.Update(ctx, &bookmark, db.Values{
			"url":         form.URL,
			"title":       form.Title,
			"description": form.Description,
			"favicon_url": form.FaviconURL,
			"is_favorite": form.IsFavorite,
		})
		if err != nil {
			return err
		}
		if public, sent := form.IsPublic.Get(); sent {
			if err := actions.SetPublic(ctx, &bookmark, public); err != nil {
				return err
			}
		}
		if sentTags {
			if err := syncTags(ctx, bookmark.UserID, &bookmark, tags); err != nil {
				return err
			}
		}
		// A new URL is a new page: the old screenshot, summary and suggestions are wrong now...
		if newURL, sent := form.URL.Get(); sent && newURL != oldURL {
			if err := model.Update(ctx, &bookmark, db.Values{"summary": nil, "summarized_at": nil, "suggested_tags": nil, "ai_status": "none"}); err != nil {
				return err
			}
			if err := event.Dispatch(ctx, events.BookmarkPageChanged{Bookmark: bookmark}); err != nil {
				return err
			}
		}

		return event.Dispatch(broadcast.ToOthers(ctx), events.BookmarkSaved{BookmarkID: bookmark.ID, UserID: bookmark.UserID})
	})
	if err != nil {
		return web.Fail(err)
	}

	return resource(r, bookmark.ID, false)
}

func Destroy(r *web.Request) *web.Response {
	bookmark, err := owned(r)
	if err != nil {
		return web.Fail(err)
	}

	err = db.Transaction(r, func(ctx context.Context) error {
		if err := model.Delete(ctx, &bookmark); err != nil {
			return err
		}

		if err := deleteUnusedTags(ctx, bookmark.UserID); err != nil {
			return err
		}

		// ToOthers: the tab that deleted it has already taken the card away.
		return event.Dispatch(broadcast.ToOthers(ctx), events.BookmarkDeleted{
			BookmarkID: bookmark.ID, UserID: bookmark.UserID, ThumbnailPath: bookmark.ThumbnailPath,
		})
	})
	if err != nil {
		return web.Fail(err)
	}

	return web.NoContent()
}

// owned reads the {bookmark} route parameter and checks that it belongs to the user...
func owned(r *web.Request) (models.Bookmark, error) {
	bookmark, err := model.FromRoute[models.Bookmark](r, "bookmark")
	if err != nil {
		return bookmark, err
	}

	return bookmark, auth.Authorize(r, models.ManageBookmark(&bookmark))
}

func resource(r *web.Request, id int64, created bool) *web.Response {
	bookmark, err := model.Query[models.Bookmark]().With("tags").Find(r, id)
	if err != nil {
		return web.Fail(err)
	}
	if created {
		return web.Created(bookmark.Resource())
	}

	return web.JSON(bookmark.Resource())
}

// checkedTags trims, lowercases and dedupes, keeping the order given. The default middleware has
// already turned blank items into null...
func checkedTags(names []*string) ([]string, *web.Response) {
	tags := []string{}
	for _, name := range names {
		if name == nil {
			continue
		}
		tag := strings.ToLower(strings.TrimSpace(*name))
		if tag != "" && !slices.Contains(tags, tag) {
			tags = append(tags, tag)
		}
	}
	if len(tags) > maxTags {
		return nil, web.Invalid("tags", "태그는 최대 10개까지 추가할 수 있습니다")
	}

	return tags, nil
}

func syncTags(ctx context.Context, userID int64, bookmark *models.Bookmark, names []string) error {
	ids := make([]int64, 0, len(names))
	for _, name := range names {
		tag, _, err := model.FirstOrCreate[models.Tag](ctx, db.Values{"user_id": userID, "name": name}, nil)
		if err != nil {
			return err
		}
		ids = append(ids, tag.ID)
	}

	if _, err := model.Sync(ctx, bookmark, "tags", ids); err != nil {
		return err
	}

	return deleteUnusedTags(ctx, userID)
}

func deleteUnusedTags(ctx context.Context, userID int64) error {
	_, err := model.Query[models.Tag]().Where("user_id", "=", userID).DoesntHave("bookmarks").Delete(ctx)

	return err
}
