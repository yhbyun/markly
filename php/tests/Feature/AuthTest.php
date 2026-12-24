<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

test('guests are sent to login', function () {
    $this->get('/')->assertRedirect('/login');
});

test('a user signs up and lands on the dashboard', function () {
    $this->post('/signup', ['email' => ' Me@Example.com ', 'password' => 'secret-pass', 'name' => ' '])
        ->assertRedirect('/');

    $user = User::sole();
    expect($user->email)->toBe('me@example.com');
    expect($user->name)->toBeNull();
    $this->assertAuthenticatedAs($user);

    $this->get('/')->assertInertia(fn (Assert $page) => $page
        ->component('Dashboard')
        ->where('auth.user.email', 'me@example.com'));
});

test('signup rejects a taken email and a short password', function () {
    User::factory()->create(['email' => 'me@example.com']);

    $this->post('/signup', ['email' => 'ME@example.com', 'password' => 'short'])
        ->assertSessionHasErrors([
            'email' => '이미 가입된 이메일입니다',
            'password' => '비밀번호는 8자 이상이어야 합니다',
        ]);
});

test('a user logs in with email and password', function () {
    $user = User::factory()->create(['email' => 'me@example.com']);

    $this->post('/login', ['email' => 'ME@example.com', 'password' => 'password'])
        ->assertRedirect('/');

    $this->assertAuthenticatedAs($user);
});

test('a wrong password and a google only account both fail the same way', function () {
    User::factory()->create(['email' => 'me@example.com']);
    User::factory()->create(['email' => 'g@example.com', 'password' => null, 'google_id' => '1']);

    foreach ([['me@example.com', 'wrong-pass'], ['g@example.com', 'anything']] as [$email, $password]) {
        $this->post('/login', ['email' => $email, 'password' => $password])
            ->assertSessionHasErrors(['email' => '이메일 또는 비밀번호가 올바르지 않습니다']);
    }

    $this->assertGuest();
});

test('logging out ends the session', function () {
    $this->actingAs(User::factory()->create())
        ->post('/logout')
        ->assertRedirect('/login');

    $this->assertGuest();
});

test('logged in users skip the login page', function () {
    $this->actingAs(User::factory()->create())->get('/login')->assertRedirect('/');
});

test('login attempts are throttled', function () {
    foreach (range(1, 20) as $_) {
        $this->post('/login', ['email' => 'me@example.com', 'password' => 'wrong-pass']);
    }

    $this->post('/login', ['email' => 'me@example.com', 'password' => 'wrong-pass'])->assertTooManyRequests();
});
