package models

import "time"

type Bookmark struct {
	ID              int64     `json:"id"`
	UserID          int64     `json:"user_id"`
	URL             string    `json:"url" db:"url"`
	Title           string    `json:"title"`
	Description     *string   `json:"description"`
	FaviconURL      *string   `json:"favicon_url" db:"favicon_url"`
	ThumbnailStatus string    `json:"thumbnail_status" db:",default"`
	ThumbnailPath   *string   `json:"thumbnail_path"`
	IsFavorite      bool      `json:"is_favorite" db:",default"`
	IsPublic        bool      `json:"is_public" db:",default"`
	ShareToken      *string   `json:"-"`
	CreatedAt       time.Time `json:"created_at"`
	UpdatedAt       time.Time `json:"updated_at"`

	User *User `json:"user,omitzero" model:"belongs_to"`
	Tags []Tag `json:"tags,omitzero" model:"belongs_to_many"`
}
