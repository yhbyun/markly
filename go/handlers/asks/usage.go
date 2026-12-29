package asks

import (
	"go.laravel.com/web"

	"app/models"
	"app/support/aibudget"
)

// Usage is the tokens the signed-in user spent in the last 24 hours, and the limit.
func Usage(r *web.Request) *web.Response {
	summary, err := aibudget.Of(r, models.CurrentUser(r).ID)
	if err != nil {
		return web.Fail(err)
	}
	return web.JSON(summary)
}
