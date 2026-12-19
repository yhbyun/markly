<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as GoogleUser;

uses(RefreshDatabase::class);

function google(array $attributes = []): void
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

test('the redirect goes to google', function () {
    google();

    $this->get('/auth/google/redirect')->assertRedirect();
});

test('a new google user gets an account without a password', function () {
    google();

    $this->get('/auth/google/callback')->assertRedirect('/');

    $user = User::sole();
    expect([$user->email, $user->google_id, $user->password])->toBe(['person@gmail.com', 'g-123', null]);
    $this->assertAuthenticatedAs($user);
});

test('a verified email links to the existing account', function () {
    $existing = User::factory()->create(['email' => 'person@gmail.com', 'name' => 'Kept']);
    google();

    $this->get('/auth/google/callback')->assertRedirect('/');

    $existing->refresh();
    expect([$existing->google_id, $existing->name, $existing->avatar_url])->toBe(['g-123', 'Kept', 'https://example.com/a.png']);
    $this->assertAuthenticatedAs($existing);
    $this->assertDatabaseCount('users', 1);
});

test('linking drops the password of an account whose email was never verified', function () {
    // Someone signed up first with the owner's address and a password of their own.
    $squatter = User::factory()->unverified()->create(['email' => 'person@gmail.com']);
    google();

    $this->get('/auth/google/callback')->assertRedirect('/');

    $squatter->refresh();
    expect($squatter->password)->toBeNull();
    expect($squatter->email_verified_at)->not->toBeNull();
    $this->post('/logout');
    $this->post('/login', ['email' => 'person@gmail.com', 'password' => 'password'])->assertSessionHasErrors('email');
});

test('an unverified email never takes over an existing account', function () {
    User::factory()->create(['email' => 'person@gmail.com']);
    google(['email_verified' => false]);

    $this->get('/auth/google/callback')
        ->assertRedirect('/login')
        ->assertSessionHasErrors('email');

    $this->assertGuest();
    expect(User::sole()->google_id)->toBeNull();
});

test('linking ends the sessions opened with the dropped password', function () {
    $squatter = User::factory()->unverified()->create(['email' => 'person@gmail.com']);
    DB::table('sessions')->insert([
        'id' => 'squatter-session',
        'user_id' => $squatter->id,
        'payload' => '',
        'last_activity' => now()->timestamp,
    ]);
    google();

    $this->get('/auth/google/callback')->assertRedirect('/');

    $this->assertDatabaseMissing('sessions', ['id' => 'squatter-session']);
});

test('an unverified google email gets no account', function () {
    google(['email_verified' => false]);

    $this->get('/auth/google/callback')
        ->assertRedirect('/login')
        ->assertSessionHasErrors(['email' => 'Google 계정의 이메일이 인증되지 않았습니다. 이메일로 로그인하거나 가입해주세요']);

    $this->assertGuest();
    $this->assertDatabaseCount('users', 0);
});

test('the login page shows the google button only when configured', function () {
    config(['services.google.client_id' => null]);
    $this->get('/login')->assertInertia(fn ($page) => $page->where('googleLogin', false));

    config(['services.google.client_id' => 'id', 'services.google.client_secret' => 'secret']);
    $this->get('/login')->assertInertia(fn ($page) => $page->where('googleLogin', true));
});
