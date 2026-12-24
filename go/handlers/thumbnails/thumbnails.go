package thumbnails

import (
	"go.laravel.com/storage"
	"go.laravel.com/web"
)

// Show serves a screenshot from the private disk. Its name is random and changes with every capture,
// so a URL can be cached forever...
func Show(r *web.Request) *web.Response {
	return web.DiskFile(storage.From(r), "thumbnails/"+r.PathValue("file")).
		WithHeader("Content-Type", "image/jpeg").
		WithHeader("Cache-Control", "public, max-age=31536000, immutable").
		WithHeader("X-Content-Type-Options", "nosniff")
}
