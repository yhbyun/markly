<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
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
            return $this->failed('Google 계정의 이메일이 인증되지 않았습니다. 이메일로 로그인하거나 가입해주세요');
        }

        Auth::login($user, remember: true);
        $request->session()->regenerate();

        return redirect()->intended('/');
    }

    /**
     * Same Google account: log in. Otherwise Google must vouch for the email: link the account
     * with that email, or create a new one without a password.
     */
    private function findOrCreate(GoogleUser $google): ?User
    {
        $user = User::where('google_id', $google->getId())->first();

        if ($user) {
            return $user;
        }

        // An address Google hasn't verified could belong to anyone: don't link it, don't create it.
        if (! ($google->getRaw()['email_verified'] ?? false)) {
            return null;
        }

        $email = Str::lower((string) $google->getEmail());
        $existing = User::where('email', $email)->first();

        if ($existing) {
            $existing->forceFill([
                'google_id' => $google->getId(),
                'avatar_url' => $existing->avatar_url ?? $google->getAvatar(),
                'name' => $existing->name ?? $google->getName(),
            ]);

            // We never verified this address: whoever signed up with it may not own it. Their
            // password goes (and with it the remember tokens made with it), or they would keep
            // a way in after the real owner links Google.
            if (! $existing->email_verified_at) {
                $existing->forceFill([
                    'password' => null,
                    'remember_token' => null,
                    'email_verified_at' => now(),
                ]);
            }

            $existing->save();

            // AuthenticateSession skips users without a password, so clearing it doesn't end
            // the sessions already open with it. Delete them (the session driver is database).
            if ($existing->wasChanged('password')) {
                DB::table('sessions')->where('user_id', $existing->id)->delete();
            }

            return $existing;
        }

        $user = User::make([
            'email' => $email,
            'name' => $google->getName(),
            'avatar_url' => $google->getAvatar(),
            'google_id' => $google->getId(),
        ]);
        // Google confirmed the address...
        $user->email_verified_at = now();
        $user->save();

        return $user;
    }

    private function failed(string $message = 'Google 로그인에 실패했습니다. 다시 시도해주세요'): RedirectResponse
    {
        return redirect('/login')->withErrors(['email' => $message]);
    }
}
