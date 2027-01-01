package models

import (
	"context"
	"slices"
	"strings"
	"time"

	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
)

// Bookmark is searchable: the search tags pick the text the index holds, heaviest first, and the
// filters every search uses. The owner is a filter on every search, so no one finds another
// user's bookmarks.
type Bookmark struct {
	ID              int64      `json:"id"`
	UserID          int64      `json:"user_id" search:"filterable"`
	URL             string     `json:"url" db:"url" search:"text"`
	Title           string     `json:"title" search:"text,weight=3"`
	Description     *string    `json:"description" search:"text,weight=2"`
	FaviconURL      *string    `json:"favicon_url" db:"favicon_url"`
	ThumbnailStatus string     `json:"thumbnail_status" db:",default"`
	ThumbnailPath   *string    `json:"thumbnail_path"`
	IsFavorite      bool       `json:"is_favorite" db:",default" search:"filterable"`
	IsPublic        bool       `json:"is_public" db:",default"`
	ShareToken      *string    `json:"-"`
	Summary         *string    `json:"summary" search:"text,weight=2"`
	SummarizedAt    *time.Time `json:"summarized_at"`
	AIStatus        string     `json:"ai_status" db:"ai_status,default"`
	// SuggestedTags is nil until an analysis has run (or after the chips were closed).
	SuggestedTags *db.JSON[[]string] `json:"suggested_tags"`
	CreatedAt     time.Time          `json:"created_at"`
	UpdatedAt     time.Time          `json:"updated_at"`

	User *User `json:"user,omitzero" model:"belongs_to"`
	Tags []Tag `json:"tags,omitzero" model:"belongs_to_many"`
}

// SearchEmbeddingDimensions makes Laravel embed each bookmark, so a search finds it by meaning.
// The AI SDK embeds with AI_EMBEDDINGS_PROVIDER (Ollama here; Anthropic has no embeddings API),
// and paraphrase-multilingual returns 768 dimensions.
func (Bookmark) SearchEmbeddingDimensions() int { return 768 }

// SearchEmbeddingInput is the text Laravel embeds: what the page is about, without the URL,
// which only stands in when there is nothing else.
func (b Bookmark) SearchEmbeddingInput() string {
	var parts []string
	for _, text := range []*string{&b.Title, b.Description, b.Summary} {
		if text != nil && strings.TrimSpace(*text) != "" {
			parts = append(parts, *text)
		}
	}
	if len(parts) == 0 {
		return b.URL
	}

	return strings.Join(parts, "\n\n")
}

// SearchNeedsReindex tells Laravel which updates change the indexed document. With an
// embedding input it can't see what the document reads, so without this every update (a
// screenshot, an AI status) would sync the bookmark again.
func (Bookmark) SearchNeedsReindex(e model.Updated[Bookmark]) bool {
	for _, column := range []string{"url", "title", "description", "summary", "is_favorite", "user_id"} {
		if _, ok := e.Changed(column); ok {
			return true
		}
	}

	return false
}

// BookmarkResource is a bookmark as the frontend reads it (Bookmark in resources/js/api.ts)...
type BookmarkResource struct {
	ID              int64      `json:"id"`
	URL             string     `json:"url"`
	Title           string     `json:"title"`
	Description     *string    `json:"description"`
	ThumbnailURL    *string    `json:"thumbnailUrl"`
	ThumbnailStatus string     `json:"thumbnailStatus"`
	FaviconURL      *string    `json:"faviconUrl"`
	Tags            []string   `json:"tags"`
	IsFavorite      bool       `json:"isFavorite"`
	IsPublic        bool       `json:"isPublic"`
	ShareURL        *string    `json:"shareUrl"`
	Summary         *string    `json:"summary" search:"text,weight=2"`
	SummarizedAt    *time.Time `json:"summarizedAt"`
	AIStatus        string     `json:"aiStatus"`
	SuggestedTags   []string   `json:"suggestedTags"`
	CreatedAt       time.Time  `json:"createdAt"`
	UpdatedAt       time.Time  `json:"updatedAt"`
}

// Resource needs the tags loaded...
func (b Bookmark) Resource() BookmarkResource {
	tags := make([]string, 0, len(b.Tags))
	for _, tag := range b.Tags {
		tags = append(tags, tag.Name)
	}
	// A suggestion the user has since added as a tag is no longer a suggestion.
	suggested := []string{}
	if b.SuggestedTags != nil {
		for _, name := range b.SuggestedTags.V {
			if !slices.Contains(tags, name) {
				suggested = append(suggested, name)
			}
		}
	}

	return BookmarkResource{
		ID:              b.ID,
		URL:             b.URL,
		Title:           b.Title,
		Description:     b.Description,
		ThumbnailURL:    b.ThumbnailURL(),
		ThumbnailStatus: b.ThumbnailStatus,
		FaviconURL:      b.FaviconURL,
		Tags:            tags,
		IsFavorite:      b.IsFavorite,
		IsPublic:        b.IsPublic,
		ShareURL:        b.ShareURL(),
		Summary:         b.Summary,
		SummarizedAt:    utc(b.SummarizedAt),
		AIStatus:        b.AIStatus,
		SuggestedTags:   suggested,
		CreatedAt:       b.CreatedAt.UTC(),
		UpdatedAt:       b.UpdatedAt.UTC(),
	}
}

// PublicBookmark is what a share page shows (PublicBookmark in resources/js/api.ts)...
type PublicBookmark struct {
	URL             string    `json:"url"`
	Title           string    `json:"title"`
	Description     *string   `json:"description"`
	ThumbnailURL    *string   `json:"thumbnailUrl"`
	ThumbnailStatus string    `json:"thumbnailStatus"`
	FaviconURL      *string   `json:"faviconUrl"`
	Tags            []string  `json:"tags"`
	CreatedAt       time.Time `json:"createdAt"`
}

func (b Bookmark) Public() PublicBookmark {
	full := b.Resource()

	return PublicBookmark{
		URL:             full.URL,
		Title:           full.Title,
		Description:     full.Description,
		ThumbnailURL:    full.ThumbnailURL,
		ThumbnailStatus: full.ThumbnailStatus,
		FaviconURL:      full.FaviconURL,
		Tags:            full.Tags,
		CreatedAt:       full.CreatedAt,
	}
}

func (b Bookmark) ShareURL() *string {
	if !b.IsPublic || b.ShareToken == nil {
		return nil
	}
	url := "/s/" + *b.ShareToken

	return &url
}

// ThumbnailURL is where the browser loads the screenshot from...
func (b Bookmark) ThumbnailURL() *string {
	if b.ThumbnailPath == nil {
		return nil
	}
	url := "/" + *b.ThumbnailPath

	return &url
}

// ManageBookmark answers 404 for someone else's bookmark, like a missing one: a 403 would tell the caller the id exists...
func ManageBookmark(bookmark *Bookmark) auth.Ability[User] {
	return func(_ context.Context, user *User) error {
		if user.ID != bookmark.UserID {
			return auth.DenyAsNotFound()
		}

		return nil
	}
}

func utc(t *time.Time) *time.Time {
	if t == nil {
		return nil
	}
	u := t.UTC()

	return &u
}
