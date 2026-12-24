<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class SignupRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge([
            'email' => Str::lower(trim((string) $this->input('email'))),
            'name' => trim((string) $this->input('name')) ?: null,
        ]);
    }

    public function rules(): array
    {
        return [
            'email' => ['required', 'email', 'max:254', 'unique:users,email'],
            'password' => ['required', 'string', Password::min(8)],
            'name' => ['nullable', 'string', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return [
            'email.required' => '이메일을 입력해주세요',
            'email.email' => '올바른 이메일 형식이 아닙니다',
            'email.max' => '올바른 이메일 형식이 아닙니다',
            'email.unique' => '이미 가입된 이메일입니다',
            'password.required' => '비밀번호를 입력해주세요',
            'password.min' => '비밀번호는 8자 이상이어야 합니다',
            'name.max' => '이름은 100자 이하로 입력해주세요',
        ];
    }
}
