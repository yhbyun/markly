package registrations

import (
	"go.laravel.com/auth"
	"go.laravel.com/hash"
	"go.laravel.com/inertia"
	"go.laravel.com/model"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"

	"app/models"
)

type SignUp struct {
	Email    string  `json:"email" transform:"lowercase"`
	Password string  `json:"password"`
	Name     *string `json:"name"`
}

func (f *SignUp) Rules() validation.Rules {
	return validation.For(f,
		rule.Field(&f.Email,
			rule.Required.Message("이메일을 입력해주세요"),
			rule.Email.Message("올바른 이메일 형식이 아닙니다"),
			rule.Max(254).Message("올바른 이메일 형식이 아닙니다"),
			rule.Message(model.Unique[models.User](), "이미 가입된 이메일입니다"),
		),
		rule.Field(&f.Password,
			rule.Required.Message("비밀번호를 입력해주세요"),
			rule.Password.Message("비밀번호는 8자 이상이어야 합니다"),
			hash.Password,
		),
		rule.Field(&f.Name, rule.Max(100).Message("이름은 100자 이하로 입력해주세요")),
	)
}

func Create(r *web.Request) *web.Response {
	return inertia.Render("Signup", nil)
}

func Store(r *web.Request) *web.Response {
	form, err := r.Validate[SignUp]()
	if err != nil {
		return web.Fail(err)
	}

	hashed, err := hash.Make(r, form.Password)
	if err != nil {
		return web.Fail(err)
	}

	user := models.User{Email: form.Email, Password: &hashed, Name: form.Name}
	if err := model.Create(r, &user); err != nil {
		return web.Fail(err)
	}

	if err := auth.Login(r, &user, true); err != nil {
		return web.Fail(err)
	}

	return web.Redirect("/")
}
