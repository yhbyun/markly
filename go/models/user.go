package models

import (
	"context"
	"strconv"
	"time"

	"go.laravel.com/auth"
	"go.laravel.com/crypt"
	"go.laravel.com/mail"
	"go.laravel.com/slack"
)

type User struct {
	ID              int64      `json:"id"`
	Name            *string    `json:"name"`
	Email           string     `json:"email"`
	EmailVerifiedAt *time.Time `json:"email_verified_at"`
	Password        *string    `json:"-"`
	AvatarURL       *string    `json:"avatar_url" db:"avatar_url"`
	GoogleID        *string    `json:"-"`
	RememberToken   *string    `json:"-"`
	// Defaults to true in the database; with the default tag, Create leaves a false out and the
	// database fills in true, so turning it off is always an update.
	WeeklyDigest bool `json:"weekly_digest" db:"weekly_digest,default"`
	// The incoming webhook the user pasted, or nil. Encrypted at rest, and never in JSON.
	SlackWebhookURL *crypt.Encrypted[string] `json:"-" db:"slack_webhook_url"`
	CreatedAt       time.Time                `json:"created_at"`
	UpdatedAt       time.Time                `json:"updated_at"`

	Bookmarks []Bookmark `json:"bookmarks,omitzero" model:"has_many"`
	Tags      []Tag      `json:"tags,omitzero" model:"has_many"`
}

// UserSummary is the user as the frontend sees it (SharedProps.auth.user)...
type UserSummary struct {
	ID        int64   `json:"id"`
	Email     string  `json:"email"`
	Name      *string `json:"name"`
	AvatarURL *string `json:"avatarUrl"`
	// WeeklyDigest says whether the Monday digest mail is on.
	WeeklyDigest bool `json:"weeklyDigest"`
	// SlackConnected says whether a Slack webhook is saved. The URL itself stays on the server.
	SlackConnected bool `json:"slackConnected"`
}

func (u User) Summary() UserSummary {
	return UserSummary{
		ID: u.ID, Email: u.Email, Name: u.Name, AvatarURL: u.AvatarURL,
		WeeklyDigest: u.WeeklyDigest, SlackConnected: u.SlackWebhookURL != nil,
	}
}

// SlackRoute is the webhook the user pasted. The zero Route, for a user without one, skips the
// Slack message of any notification.
func (u User) SlackRoute() slack.Route {
	if u.SlackWebhookURL == nil {
		return slack.Route{}
	}
	return slack.Route{Webhook: u.SlackWebhookURL.Value}
}

// MailAddress is where notifications mail goes.
func (u User) MailAddress() mail.Address {
	name := ""
	if u.Name != nil {
		name = *u.Name
	}

	return mail.Address{Name: name, Email: u.Email}
}

func (u User) AuthIdentifier() string {
	return strconv.FormatInt(u.ID, 10)
}

func (u User) AuthPassword() string {
	if u.Password == nil {
		return ""
	}

	return *u.Password
}

func (u User) AuthRememberToken() string {
	if u.RememberToken == nil {
		return ""
	}

	return *u.RememberToken
}

func CurrentUser(ctx context.Context) *User {
	return auth.User[User](ctx)
}
