<?php

use Inertia\Testing\AssertableInertia as Assert;

test('the login page renders the shared frontend', function () {
    $this->get('/login')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Login')
            ->where('name', config('app.name'))
            ->where('auth.user', null)
            ->has('googleLogin'));
});

test('the home page sends guests to login', function () {
    $this->get('/')->assertRedirect('/login');
});
