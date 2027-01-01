package feature_test

import (
	"fmt"
	"net/url"
	"slices"
	"testing"
	"time"

	"app/database/factories"
	"app/models"
)

type listPage struct {
	Items []struct {
		ID int64 `json:"id"`
	} `json:"items"`
	Total      int     `json:"total"`
	NextCursor *string `json:"nextCursor"`
}

func (p listPage) ids() []int64 {
	var ids []int64
	for _, item := range p.Items {
		ids = append(ids, item.ID)
	}

	return ids
}

func TestPagesFollowTheCursorAndIgnoreDeletesInBetween(t *testing.T) {
	client, user := actingUser(t)
	now := time.Now()
	bookmarks := client.CreateMany(5, factories.Bookmark.For(user), func(b *models.Bookmark) { b.CreatedAt = now })
	var newestFirst []int64
	for _, b := range bookmarks {
		newestFirst = append([]int64{b.ID}, newestFirst...)
	}
	slices.SortFunc(newestFirst, func(a, b int64) int { return int(b - a) })

	first := client.GetJSON("/api/bookmarks?limit=2").AssertJSONPath("total", 5).JSON[listPage]()
	if !slices.Equal(first.ids(), newestFirst[:2]) {
		t.Fatalf("first page = %v, want %v", first.ids(), newestFirst[:2])
	}

	// Deleting a loaded item would shift an offset by one; a cursor doesn't move...
	client.DeleteJSON(fmt.Sprintf("/api/bookmarks/%d", newestFirst[0])).AssertNoContent()

	second := client.GetJSON("/api/bookmarks?limit=2&cursor=" + url.QueryEscape(*first.NextCursor)).JSON[listPage]()
	if !slices.Equal(second.ids(), newestFirst[2:4]) {
		t.Fatalf("second page = %v, want %v", second.ids(), newestFirst[2:4])
	}

	last := client.GetJSON("/api/bookmarks?limit=2&cursor=" + url.QueryEscape(*second.NextCursor)).JSON[listPage]()
	if !slices.Equal(last.ids(), newestFirst[4:]) || last.NextCursor != nil {
		t.Fatalf("last page = %v, next = %v", last.ids(), last.NextCursor)
	}
}

func TestSearchMatchesTitleDescriptionAndURLLiterally(t *testing.T) {
	client, user := actingUser(t)
	mine := factories.Bookmark.For(user)
	title := client.Create(mine, func(b *models.Bookmark) { b.Title = "Eloquent tips"; b.URL = "https://a.example.com" })
	description := client.Create(mine, func(b *models.Bookmark) {
		b.Title = "x"
		b.Description = new("about ELOQUENT")
		b.URL = "https://b.example.com"
	})
	byURL := client.Create(mine, func(b *models.Bookmark) { b.Title = "y"; b.URL = "https://eloquent.example.com" })
	percent := client.Create(mine, func(b *models.Bookmark) { b.Title = "100% coverage"; b.URL = "https://c.example.com" })
	client.Create(mine, func(b *models.Bookmark) { b.Title = "100 coverage"; b.URL = "https://d.example.com" })
	client.Create(factories.Bookmark, func(b *models.Bookmark) { b.Title = "Eloquent elsewhere" }) // someone else's

	search := func(q string) []int64 {
		ids := client.GetJSON("/api/bookmarks?q=" + url.QueryEscape(q)).JSON[listPage]().ids()
		slices.Sort(ids)

		return ids
	}

	if got, want := search("eloquent"), []int64{title.ID, description.ID, byURL.ID}; !slices.Equal(got, want) {
		t.Errorf("eloquent: got %v, want %v", got, want)
	}
	if got := search("100%"); !slices.Equal(got, []int64{percent.ID}) {
		t.Errorf("100%%: got %v", got)
	}
	if got := search("_"); len(got) != 0 {
		t.Errorf("_: got %v", got)
	}
}

func TestALimitOutOfRangeFallsBackToTheDefault(t *testing.T) {
	client, user := actingUser(t)
	client.CreateMany(30, factories.Bookmark.For(user))

	// r.Query drops an optional parameter that fails its rules and keeps the zero value...
	page := client.GetJSON("/api/bookmarks?limit=1000").AssertOK().JSON[listPage]()
	if len(page.Items) != 24 || page.NextCursor == nil {
		t.Fatalf("limit=1000: %d items, next = %v", len(page.Items), page.NextCursor)
	}
}

// The search engine in tests is "database" (tests/tests.go): it searches the test database, so no
// Meilisearch is needed here. Typo tolerance and ranking only show up on the real engine.

func TestSearchReadsTheSummaryToo(t *testing.T) {
	client, user := actingUser(t)
	bookmark := client.Create(factories.Bookmark.For(user), func(b *models.Bookmark) {
		b.Title = "x"
		b.Summary = new("How Octane keeps the app in memory")
	})

	page := client.GetJSON("/api/bookmarks?q=octane").AssertJSONPath("total", 1).JSON[listPage]()
	if !slices.Equal(page.ids(), []int64{bookmark.ID}) {
		t.Fatalf("got %v, want %d", page.ids(), bookmark.ID)
	}
}

func TestSearchPagesGoByPageNumber(t *testing.T) {
	client, user := actingUser(t)
	client.CreateMany(3, factories.Bookmark.For(user), func(b *models.Bookmark) { b.Title = "Queues" })

	first := client.GetJSON("/api/bookmarks?q=queues&limit=2").AssertJSONPath("total", 3).JSON[listPage]()
	if len(first.Items) != 2 || first.NextCursor == nil || *first.NextCursor != "2" {
		t.Fatalf("first page: %v, next = %v", first.ids(), first.NextCursor)
	}

	second := client.GetJSON("/api/bookmarks?q=queues&limit=2&cursor=2").JSON[listPage]()
	if len(second.Items) != 1 || second.NextCursor != nil {
		t.Fatalf("second page: %v, next = %v", second.ids(), second.NextCursor)
	}

	seen := append(first.ids(), second.ids()...)
	slices.Sort(seen)
	if len(slices.Compact(seen)) != 3 {
		t.Fatalf("pages repeat a bookmark: %v then %v", first.ids(), second.ids())
	}
}

func TestSearchKeepsTheTagAndFavoriteFilters(t *testing.T) {
	client, user := actingUser(t)
	mine := factories.Bookmark.For(user)
	tagged := client.Create(mine, func(b *models.Bookmark) { b.Title = "Horizon" })
	favorite := client.Create(mine, func(b *models.Bookmark) { b.Title = "Horizon"; b.IsFavorite = true })
	client.PatchJSON(fmt.Sprintf("/api/bookmarks/%d", tagged.ID), map[string]any{"tags": []string{"queue"}}).AssertOK()

	withTag := client.GetJSON("/api/bookmarks?q=horizon&tag=QUEUE").
		AssertJSONPath("total", 1).
		AssertJSONPath("items.0.tags", []any{"queue"}).
		JSON[listPage]()
	if !slices.Equal(withTag.ids(), []int64{tagged.ID}) {
		t.Errorf("tag: got %v, want %d", withTag.ids(), tagged.ID)
	}

	favorites := client.GetJSON("/api/bookmarks?q=horizon&favorite=1").AssertJSONPath("total", 1).JSON[listPage]()
	if !slices.Equal(favorites.ids(), []int64{favorite.ID}) {
		t.Errorf("favorite: got %v, want %d", favorites.ids(), favorite.ID)
	}

	client.GetJSON("/api/bookmarks?q=horizon&tag=nothing").AssertJSONPath("total", 0)
}

func TestSearchNeverFindsSomeoneElsesBookmarks(t *testing.T) {
	client, user := actingUser(t)
	client.Create(factories.Bookmark, func(b *models.Bookmark) { b.Title = "Reverb" })
	mine := client.Create(factories.Bookmark.For(user), func(b *models.Bookmark) { b.Title = "Reverb" })

	page := client.GetJSON("/api/bookmarks?q=reverb").AssertJSONPath("total", 1).JSON[listPage]()
	if !slices.Equal(page.ids(), []int64{mine.ID}) {
		t.Fatalf("got %v, want %d", page.ids(), mine.ID)
	}
}
