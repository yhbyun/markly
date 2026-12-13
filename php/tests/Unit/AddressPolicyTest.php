<?php

namespace Tests\Unit;

use App\Support\Fetch\AddressPolicy;
use App\Support\Fetch\BlockedUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AddressPolicyTest extends TestCase
{
    #[DataProvider('blockedIps')]
    public function test_internal_addresses_are_blocked(string $ip): void
    {
        $this->assertTrue(AddressPolicy::isBlockedIp($ip));
    }

    public static function blockedIps(): array
    {
        return array_map(fn ($ip) => [$ip], [
            '127.0.0.1', '10.1.2.3', '172.16.0.1', '192.168.1.1', '169.254.169.254', '100.64.0.1', '0.0.0.0',
            '::1', '[::1]', '::ffff:127.0.0.1', 'fd00::1', 'fe80::1', 'not-an-ip',
        ]);
    }

    public function test_public_addresses_are_allowed(): void
    {
        foreach (['93.184.215.14', '8.8.8.8', '2606:4700::6810:84e5'] as $ip) {
            $this->assertFalse(AddressPolicy::isBlockedIp($ip), $ip);
        }
    }

    #[DataProvider('blockedUrls')]
    public function test_unfetchable_urls_are_rejected(string $url): void
    {
        $this->expectException(BlockedUrl::class);

        AddressPolicy::assertFetchable($url);
    }

    public static function blockedUrls(): array
    {
        return array_map(fn ($url) => [$url], [
            'ftp://example.com/', 'file:///etc/passwd', 'http://user:pass@example.com/', 'http://example.com:22/',
            'http://127.0.0.1/', 'http://[::1]/', 'http://[::ffff:127.0.0.1]/', 'http://169.254.169.254/latest/',
            'http://localhost/', 'http://app.localhost/', 'http://2130706433/', 'http://0x7f.1/',
        ]);
    }

    public function test_ordinary_urls_pass(): void
    {
        $this->assertSame('https://example.com/a', AddressPolicy::assertFetchable('https://example.com/a')->toAsciiString());
        $this->assertSame('http://example.com:8080/', AddressPolicy::assertFetchable('http://example.com:8080')->toAsciiString());
    }
}
