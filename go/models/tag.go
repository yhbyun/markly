package models

type Tag struct {
	ID     int64  `json:"id"`
	UserID int64  `json:"user_id"`
	Name   string `json:"name"`

	User           *User      `json:"user,omitzero" model:"belongs_to"`
	Bookmarks      []Bookmark `json:"bookmarks,omitzero" model:"belongs_to_many"`
	BookmarksCount *int       `json:"bookmarks_count,omitzero" model:"count"`
}
