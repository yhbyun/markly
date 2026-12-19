<?php

use App\Support\Fetch\AddressPolicy;
use App\Support\Fetch\BlockedUrl;

test('internal addresses are blocked', function (string $ip) {
    expect(AddressPolicy::isBlockedIp($ip))->toBeTrue();
})->with([
    '127.0.0.1', '10.1.2.3', '172.16.0.1', '192.168.1.1', '169.254.169.254', '100.64.0.1', '0.0.0.0',
    '::1', '[::1]', '::ffff:127.0.0.1', 'fd00::1', 'fe80::1', 'not-an-ip',
]);

test('public addresses are allowed', function () {
    foreach (['93.184.215.14', '8.8.8.8', '2606:4700::6810:84e5'] as $ip) {
        expect(AddressPolicy::isBlockedIp($ip))->toBeFalse($ip);
    }
});

test('unfetchable urls are rejected', function (string $url) {
    AddressPolicy::assertFetchable($url);
})->throws(BlockedUrl::class)->with([
    'ftp://example.com/', 'file:///etc/passwd', 'http://user:pass@example.com/', 'http://example.com:22/',
    'http://127.0.0.1/', 'http://[::1]/', 'http://[::ffff:127.0.0.1]/', 'http://169.254.169.254/latest/',
    'http://localhost/', 'http://app.localhost/', 'http://2130706433/', 'http://0x7f.1/',
]);

test('ordinary urls pass', function () {
    expect(AddressPolicy::assertFetchable('https://example.com/a')->toAsciiString())->toBe('https://example.com/a');
    expect(AddressPolicy::assertFetchable('http://example.com:8080')->toAsciiString())->toBe('http://example.com:8080/');
});
