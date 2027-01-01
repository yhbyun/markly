package bootstrap

import (
	"net/http"
	"os"
	"strings"

	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/db/sqlite"
	"go.laravel.com/inertia"
	"go.laravel.com/web"

	"app/commands"
	"app/database/migrations"
	"app/database/schema"
	"app/database/seeders"
	"app/jobs"
	"app/listeners"
	"app/models"
	"app/resources"
	"app/routes"
	"app/services"
	"app/support/security"
)

func Options() laravel.Options {
	return laravel.Options{
		Routes: laravel.Routes{
			Web:      routes.Web,
			API:      routes.API,
			Channels: routes.Channels,
			Health:   "/up",
		},
		Middleware: func(m *laravel.Middleware, cfg *config.Config) {
			// Behind a TLS proxy or load balancer: its address, so https and client IPs are seen...
			if proxies := os.Getenv("TRUSTED_PROXIES"); proxies != "" {
				m.Proxies = strings.Split(proxies, ",")
			}

			m.Web.Append(auth.Session[models.User]{})
			m.Web.Append(security.Headers{})

			m.Web.Append(inertia.Middleware{
				Share:     share,
				ErrorPage: "Error",
			})
		},
		Views: resources.Views,

		Drivers:    []db.Driver{sqlite.Driver},
		Migrations: migrations.All,
		Schema:     schema.Dumps,
		Seeders:    seeders.All,

		Commands:  commands.All,
		Schedule:  commands.Schedule,
		Listeners: listeners.All,
		Jobs:      jobs.All,

		Searchable: []any{models.Bookmark{}},
		Configure: func(cfg *config.Config, env *config.Env) {
			// Markly always runs a queue worker: index writes wait for it, and retry while the
			// search engine is down.
			cfg.Search.Queue = env.Bool("SEARCH_QUEUE", true)
		},

		Services: laravel.BuildServices(services.New),

		Errors: web.Errors{Render: renderError},
	}
}

// renderError gives the dashboard a message it can show: an unknown id and someone else's get the same words...
func renderError(r *web.Request, err error) *web.Response {
	if web.StatusOf(err) == http.StatusNotFound && strings.HasPrefix(r.URL.Path, "/api/bookmarks/") {
		return web.JSON(map[string]string{"message": "북마크를 찾을 수 없습니다"}).WithStatus(http.StatusNotFound)
	}

	return nil
}

// Matches SharedProps in resources/js/types.ts...
func share(r *web.Request) (inertia.Props, error) {
	var user any
	if current := models.CurrentUser(r); current != nil {
		user = current.Summary()
	}

	return inertia.Props{
		"name":        config.From(r).App.Name,
		"auth":        map[string]any{"user": user},
		"googleLogin": services.From(r).GoogleLogin,
	}, nil
}
