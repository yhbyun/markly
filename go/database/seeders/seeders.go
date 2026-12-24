package seeders

import (
	"context"

	laravel "go.laravel.com"

	"go.laravel.com/model"

	"app/database/factories"
	"app/models"
)

var All = []laravel.Seeder{
	{Name: "database", Run: database, WithoutEvents: true},
}

func database(ctx context.Context) error {
	user, err := factories.User.Create(ctx, func(user *models.User) {
		user.Name = new("Test User")
		user.Email = "test@example.com"
	})
	if err != nil {
		return err
	}

	var tags []models.Tag
	for _, name := range []string{"laravel", "php", "rust", "go"} {
		tag := models.Tag{UserID: user.ID, Name: name}
		if err := model.Create(ctx, &tag); err != nil {
			return err
		}
		tags = append(tags, tag)
	}

	for i, b := range []models.Bookmark{
		{URL: "https://laravel.com/docs", Title: "Laravel docs"},
		{URL: "https://laravel.com/rust/docs", Title: "Laravel for Rust docs"},
		{URL: "https://laravel.com/go/docs", Title: "Laravel for Go docs", IsFavorite: true},
	} {
		b.UserID = user.ID
		if err := model.Create(ctx, &b); err != nil {
			return err
		}
		if err := model.AttachTo(ctx, &b, "tags", tags[0].ID, tags[i+1].ID); err != nil {
			return err
		}
	}

	return nil
}
