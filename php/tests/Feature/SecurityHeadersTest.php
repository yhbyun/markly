<?php

test('pages carry the basic headers', function () {
    $this->get('/login')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeaderMissing('Content-Security-Policy');
});

test('production adds a content security policy without third party scripts', function () {
    $this->app['env'] = 'production';

    $csp = $this->get('/login')->headers->get('Content-Security-Policy');

    $this->assertStringContainsString("script-src 'self';", $csp);
    $this->assertStringNotContainsString('google', $csp);

    // Plain http: upgrading would break our own redirects.
    $this->assertStringNotContainsString('upgrade-insecure-requests', $csp);

    $secure = $this->get('https://localhost/login')->headers->get('Content-Security-Policy');
    $this->assertStringContainsString('upgrade-insecure-requests', $secure);
});
