package actions

import (
	"context"
	"crypto/rand"

	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/storage"

	"app/models"
)

// SetPublic: public gets a fresh share token, so a link from an earlier share stays dead. Private
// clears the token, and the screenshot gets a new file name, because the old name was on the share page...
func SetPublic(ctx context.Context, bookmark *models.Bookmark, public bool) error {
	if public == bookmark.IsPublic && (!public || bookmark.ShareToken != nil) {
		return nil
	}

	values := db.Values{"is_public": public, "share_token": nil}
	if public {
		values["share_token"] = rand.Text()[:22]
	}

	// Copy now, delete the old name after the commit: if the transaction rolls back,
	// the row still points at a file that exists.
	if !public && bookmark.ThumbnailPath != nil {
		old := *bookmark.ThumbnailPath
		renamed := "thumbnails/" + rand.Text()[:22] + ".jpg"
		if err := storage.Copy(ctx, old, renamed); err == nil {
			values["thumbnail_path"] = renamed
			if err := db.AfterCommit(ctx, func(ctx context.Context) error {
				return storage.Delete(ctx, old)
			}); err != nil {
				return err
			}
		}
	}

	return model.Update(ctx, bookmark, values)
}
