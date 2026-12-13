package factories

import (
	"go.laravel.com/factory"

	"app/models"
)

var Bookmark = factory.New(func(fake *factory.Faker) models.Bookmark {
	return models.Bookmark{
		URL:   fake.URL(),
		Title: fake.Sentence(),
	}
}).For("user", User)

var Tag = factory.New(func(fake *factory.Faker) models.Tag {
	return models.Tag{Name: fake.Unique().Word()}
}).For("user", User)

func Favorite(_ *factory.Faker, bookmark *models.Bookmark) {
	bookmark.IsFavorite = true
}
