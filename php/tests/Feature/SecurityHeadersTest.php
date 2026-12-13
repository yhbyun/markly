<?php

namespace Tests\Feature;

use Tests\TestCase;

class SecurityHeadersTest extends TestCase
{
    public function test_pages_carry_the_basic_headers(): void
    {
        $this->get('/login')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeaderMissing('Content-Security-Policy');
    }

    public function test_production_adds_a_content_security_policy_without_third_party_scripts(): void
    {
        $this->app['env'] = 'production';

        $csp = $this->get('/login')->headers->get('Content-Security-Policy');

        $this->assertStringContainsString("script-src 'self';", $csp);
        $this->assertStringNotContainsString('google', $csp);
        // Plain http: upgrading would break our own redirects.
        $this->assertStringNotContainsString('upgrade-insecure-requests', $csp);

        $secure = $this->get('https://localhost/login')->headers->get('Content-Security-Policy');
        $this->assertStringContainsString('upgrade-insecure-requests', $secure);
    }
}
