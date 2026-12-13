package feature_test

import (
	"go.laravel.com/laraveltest"

	"app/services"
)

func servicesOf(client *laraveltest.Client) *services.Services {
	return services.From(client.Context())
}
