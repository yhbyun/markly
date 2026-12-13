<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_sent_to_login(): void
    {
        $this->get('/')->assertRedirect('/login');
    }

    public function test_a_user_signs_up_and_lands_on_the_dashboard(): void
    {
        $this->post('/signup', ['email' => ' Me@Example.com ', 'password' => 'secret-pass', 'name' => ' '])
            ->assertRedirect('/');

        $user = User::sole();
        $this->assertSame('me@example.com', $user->email);
        $this->assertNull($user->name);
        $this->assertAuthenticatedAs($user);

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard')
            ->where('auth.user.email', 'me@example.com'));
    }

    public function test_signup_rejects_a_taken_email_and_a_short_password(): void
    {
        User::factory()->create(['email' => 'me@example.com']);

        $this->post('/signup', ['email' => 'ME@example.com', 'password' => 'short'])
            ->assertSessionHasErrors([
                'email' => '이미 가입된 이메일입니다',
                'password' => '비밀번호는 8자 이상이어야 합니다',
            ]);
    }

    public function test_a_user_logs_in_with_email_and_password(): void
    {
        $user = User::factory()->create(['email' => 'me@example.com']);

        $this->post('/login', ['email' => 'ME@example.com', 'password' => 'password'])
            ->assertRedirect('/');

        $this->assertAuthenticatedAs($user);
    }

    public function test_a_wrong_password_and_a_google_only_account_both_fail_the_same_way(): void
    {
        User::factory()->create(['email' => 'me@example.com']);
        User::factory()->create(['email' => 'g@example.com', 'password' => null, 'google_id' => '1']);

        foreach ([['me@example.com', 'wrong-pass'], ['g@example.com', 'anything']] as [$email, $password]) {
            $this->post('/login', ['email' => $email, 'password' => $password])
                ->assertSessionHasErrors(['email' => '이메일 또는 비밀번호가 올바르지 않습니다']);
        }

        $this->assertGuest();
    }

    public function test_logging_out_ends_the_session(): void
    {
        $this->actingAs(User::factory()->create())
            ->post('/logout')
            ->assertRedirect('/login');

        $this->assertGuest();
    }

    public function test_logged_in_users_skip_the_login_page(): void
    {
        $this->actingAs(User::factory()->create())->get('/login')->assertRedirect('/');
    }

    public function test_login_attempts_are_throttled(): void
    {
        foreach (range(1, 20) as $_) {
            $this->post('/login', ['email' => 'me@example.com', 'password' => 'wrong-pass']);
        }

        $this->post('/login', ['email' => 'me@example.com', 'password' => 'wrong-pass'])->assertTooManyRequests();
    }
}
