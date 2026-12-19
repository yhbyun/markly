<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as GoogleUser;
use Tests\TestCase;

class GoogleLoginTest extends TestCase
{
    use RefreshDatabase;

    private function google(array $attributes = []): void
    {
        Socialite::fake('google', GoogleUser::fake([
            'id' => 'g-123',
            'name' => 'Google Person',
            'email' => 'Person@Gmail.com',
            'avatar' => 'https://example.com/a.png',
            'email_verified' => true,
            ...$attributes,
        ]));
    }

    public function test_the_redirect_goes_to_google(): void
    {
        $this->google();

        $this->get('/auth/google/redirect')->assertRedirect();
    }

    public function test_a_new_google_user_gets_an_account_without_a_password(): void
    {
        $this->google();

        $this->get('/auth/google/callback')->assertRedirect('/');

        $user = User::sole();
        $this->assertSame(['person@gmail.com', 'g-123', null], [$user->email, $user->google_id, $user->password]);
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_verified_email_links_to_the_existing_account(): void
    {
        $existing = User::factory()->create(['email' => 'person@gmail.com', 'name' => 'Kept']);
        $this->google();

        $this->get('/auth/google/callback')->assertRedirect('/');

        $existing->refresh();
        $this->assertSame(['g-123', 'Kept', 'https://example.com/a.png'], [$existing->google_id, $existing->name, $existing->avatar_url]);
        $this->assertAuthenticatedAs($existing);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_linking_drops_the_password_of_an_account_whose_email_was_never_verified(): void
    {
        // Someone signed up first with the owner's address and a password of their own.
        $squatter = User::factory()->unverified()->create(['email' => 'person@gmail.com']);
        $this->google();

        $this->get('/auth/google/callback')->assertRedirect('/');

        $squatter->refresh();
        $this->assertNull($squatter->password);
        $this->assertNotNull($squatter->email_verified_at);
        $this->post('/logout');
        $this->post('/login', ['email' => 'person@gmail.com', 'password' => 'password'])->assertSessionHasErrors('email');
    }

    public function test_an_unverified_email_never_takes_over_an_existing_account(): void
    {
        User::factory()->create(['email' => 'person@gmail.com']);
        $this->google(['email_verified' => false]);

        $this->get('/auth/google/callback')
            ->assertRedirect('/login')
            ->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->assertNull(User::sole()->google_id);
    }

    public function test_linking_ends_the_sessions_opened_with_the_dropped_password(): void
    {
        $squatter = User::factory()->unverified()->create(['email' => 'person@gmail.com']);
        DB::table('sessions')->insert([
            'id' => 'squatter-session',
            'user_id' => $squatter->id,
            'payload' => '',
            'last_activity' => now()->timestamp,
        ]);
        $this->google();

        $this->get('/auth/google/callback')->assertRedirect('/');

        $this->assertDatabaseMissing('sessions', ['id' => 'squatter-session']);
    }

    public function test_an_unverified_google_email_gets_no_account(): void
    {
        $this->google(['email_verified' => false]);

        $this->get('/auth/google/callback')
            ->assertRedirect('/login')
            ->assertSessionHasErrors(['email' => 'Google 계정의 이메일이 인증되지 않았습니다. 이메일로 로그인하거나 가입해주세요']);

        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_the_login_page_shows_the_google_button_only_when_configured(): void
    {
        config(['services.google.client_id' => null]);
        $this->get('/login')->assertInertia(fn ($page) => $page->where('googleLogin', false));

        config(['services.google.client_id' => 'id', 'services.google.client_secret' => 'secret']);
        $this->get('/login')->assertInertia(fn ($page) => $page->where('googleLogin', true));
    }
}
