<?php

namespace App\Support\Fetch;

use Symfony\Component\HttpFoundation\IpUtils;
use Uri\WhatWg\Url;

/**
 * Which URLs and IP addresses the server may contact on a user's behalf (SSRF defence).
 * The same ranges as the Go and Rust versions.
 */
class AddressPolicy
{
    private const BLOCKED = [
        // IPv4: this network, private, carrier-grade NAT, loopback, link-local (cloud metadata),
        // IETF protocol, documentation, 6to4 relay, benchmarking, multicast, reserved.
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
        '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15',
        '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
        // IPv6: IPv4-compatible and IPv4-mapped (::ffff:127.0.0.1), NAT64, discard, IETF/Teredo,
        // documentation, 6to4, unique local, link-local, site-local, multicast.
        '::/96', '::ffff:0:0/96', '64:ff9b::/96', '64:ff9b:1::/48', '100::/64', '2001::/23',
        '2001:db8::/32', '2002::/16', '3fff::/20', 'fc00::/7', 'fe80::/10', 'fec0::/10', 'ff00::/8',
    ];

    public static function isBlockedIp(string $ip): bool
    {
        $ip = trim($ip, '[]');

        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return true;
        }

        return IpUtils::checkIp($ip, self::BLOCKED)
            && ! in_array($ip, config('markly.fetch.trusted_ips', []), true);
    }

    /**
     * Scheme, credentials, port and (for IP literals) the address. Host names are checked
     * again at connect time, against the address they actually resolved to.
     */
    public static function assertFetchable(string $raw): Url
    {
        $url = Url::parse($raw);

        if (! $url || ! in_array($url->getScheme(), ['http', 'https'], true)) {
            throw new BlockedUrl('only http(s) URLs');
        }
        if (filled($url->getUsername()) || filled($url->getPassword())) {
            throw new BlockedUrl('credentials in the URL');
        }

        $port = $url->getPort() ?? ($url->getScheme() === 'https' ? 443 : 80);
        if (! in_array($port, config('markly.fetch.ports'), true)) {
            throw new BlockedUrl("port {$port}");
        }

        $host = (string) $url->getAsciiHost();
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost')) {
            throw new BlockedUrl("host {$host}");
        }
        if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) && self::isBlockedIp($host)) {
            throw new BlockedUrl("address {$host}");
        }

        return $url;
    }
}
