<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

class LoginRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge(['email' => Str::lower(trim((string) $this->input('email')))]);
    }

    public function rules(): array
    {
        return [
            'email' => ['required', 'email', 'max:254'],
            'password' => ['required', 'string'],
        ];
    }

    public function messages(): array
    {
        return [
            'email.required' => '이메일을 입력해주세요',
            'email.email' => '올바른 이메일 형식이 아닙니다',
            'email.max' => '올바른 이메일 형식이 아닙니다',
            'password.required' => '비밀번호를 입력해주세요',
        ];
    }
}
