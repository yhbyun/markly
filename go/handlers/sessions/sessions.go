package sessions

import (
	"go.laravel.com/auth"
	"go.laravel.com/inertia"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"

	"app/models"
)

type Login struct {
	Email    string `json:"email" transform:"lowercase"`
	Password string `json:"password"`
}

func (f *Login) Rules() validation.Rules {
	return validation.For(f,
		rule.Field(&f.Email,
			rule.Required.Message("이메일을 입력해주세요"),
			rule.Email.Message("올바른 이메일 형식이 아닙니다"),
			rule.Max(254).Message("올바른 이메일 형식이 아닙니다"),
		),
		rule.Field(&f.Password, rule.Required.Message("비밀번호를 입력해주세요")),
	)
}

func Create(r *web.Request) *web.Response {
	return inertia.Render("Login", nil)
}

// Store fails the same way for a wrong password and for a Google-only account (no password)...
func Store(r *web.Request) *web.Response {
	form, err := r.Validate[Login]()
	if err != nil {
		return web.Fail(err)
	}

	user, err := auth.Validate[models.User](r, form.Email, form.Password)
	if err != nil {
		return web.Fail(err)
	}
	if user == nil {
		return web.Invalid("email", "이메일 또는 비밀번호가 올바르지 않습니다")
	}

	if err := auth.Login(r, user, true); err != nil {
		return web.Fail(err)
	}

	return auth.RedirectIntended("/")
}

func Destroy(r *web.Request) *web.Response {
	if err := auth.Logout(r); err != nil {
		return web.Fail(err)
	}

	inertia.ClearHistory(r)

	return web.Redirect("/login")
}
