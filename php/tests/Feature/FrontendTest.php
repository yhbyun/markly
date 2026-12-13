<?php

namespace Tests\Feature;

use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class FrontendTest extends TestCase
{
    public function test_the_login_page_renders_the_shared_frontend(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Login')
                ->where('name', config('app.name'))
                ->where('auth.user', null)
                ->has('googleLogin'));
    }

    public function test_the_home_page_sends_guests_to_login(): void
    {
        $this->get('/')->assertRedirect('/login');
    }
}
