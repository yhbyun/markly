<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Laravel\Socialite\Contracts\User as GoogleUser;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirect;
use Throwable;

class GoogleController extends Controller
{
    public function redirect(): SymfonyRedirect
    {
        return Socialite::driver('google')->redirect();
    }

    public function callback(Request $request): RedirectResponse
    {
        try {
            $google = Socialite::driver('google')->user();
        } catch (Throwable $e) {
            // Cancelled consent, a stale state value, or Google being unreachable.
            report($e);

            return $this->failed();
        }

        $user = $this->findOrCreate($google);

        if (! $user) {
            return $this->failed('이 이메일로 가입된 계정이 있습니다. 이메일로 로그인해주세요');
        }

        Auth::login($user, remember: true);
        $request->session()->regenerate();

        return redirect()->intended('/');
    }

    /**
     * Same Google account: log in. Same verified email: link the Google account to it.
     * Otherwise: a new account without a password.
     */
    private function findOrCreate(GoogleUser $google): ?User
    {
        $user = User::where('google_id', $google->getId())->first();

        if ($user) {
            return $user;
        }

        $email = Str::lower((string) $google->getEmail());
        $existing = User::where('email', $email)->first();

        if ($existing) {
            // Linking an unverified address would hand the account to whoever typed it at Google.
            if (! ($google->getRaw()['email_verified'] ?? false)) {
                return null;
            }

            $existing->forceFill([
                'google_id' => $google->getId(),
                'avatar_url' => $existing->avatar_url ?? $google->getAvatar(),
                'name' => $existing->name ?? $google->getName(),
            ])->save();

            return $existing;
        }

        return User::create([
            'email' => $email,
            'name' => $google->getName(),
            'avatar_url' => $google->getAvatar(),
            'google_id' => $google->getId(),
        ]);
    }

    private function failed(string $message = 'Google 로그인에 실패했습니다. 다시 시도해주세요'): RedirectResponse
    {
        return redirect('/login')->withErrors(['email' => $message]);
    }
}
