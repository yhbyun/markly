package feature_test

import (
	"fmt"
	"net/url"
	"testing"

	"go.laravel.com/httpclienttest"
	"go.laravel.com/laraveltest"

	"app/tests"
)

// One user story end to end, every outside dependency faked: the page (httpclienttest), the browser
// (processtest, with the real in-process proxy), the disk (FakeDisk). The queue runs the job inline...
func TestSignUpSaveAPageGetItsScreenshotAndShareIt(t *testing.T) {
	client := tests.New(t, laraveltest.FakeDisk(), laraveltest.Env(map[string]string{"QUEUE_CONNECTION": "sync"}))
	fakeBrowser(client)
	httpclienttest.New(client).Respond("example.com/*", httpclienttest.Text(
		`<title>Example article</title><meta name="description" content="Worth keeping">`,
	).WithHeader("Content-Type", "text/html"))

	client.Post("/signup", url.Values{"email": {"reader@example.com"}, "password": {"long-enough"}, "name": {"독자"}}).
		AssertRedirect("/")

	created := client.PostJSON("/api/bookmarks", map[string]any{"url": "https://example.com/article", "tags": []string{"read"}}).
		AssertCreated().
		AssertJSON(map[string]any{"title": "Example article", "description": "Worth keeping"}).
		JSON[struct {
		ID int64 `json:"id"`
	}]()

	// The job already ran (sync queue): the card has its picture...
	card := client.GetJSON(fmt.Sprintf("/api/bookmarks/%d", created.ID)).
		AssertJSONPath("thumbnailStatus", "ready").
		JSON[struct {
		ThumbnailURL string `json:"thumbnailUrl"`
	}]()
	client.Get(card.ThumbnailURL).AssertOK().AssertHeader("Content-Type", "image/jpeg")

	share := client.PatchJSON(fmt.Sprintf("/api/bookmarks/%d", created.ID), map[string]any{"isPublic": true}).
		JSON[struct {
		ShareURL string `json:"shareUrl"`
	}]()
	client.Post("/logout", nil).AssertGuest()

	client.Get(share.ShareURL).
		AssertInertia("SharedBookmark").
		AssertProp("bookmark.title", "Example article").
		AssertProp("bookmark.thumbnailUrl", card.ThumbnailURL).
		AssertProp("bookmark.tags", []any{"read"}).
		AssertProp("owner.name", "독자")
}
