<?php

namespace App\Support\Fetch;

use GuzzleHttp\Psr7\Stream;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;
use Uri\WhatWg\Url;

/**
 * GETs a user-supplied URL through Laravel's HTTP client without letting it reach
 * internal addresses.
 *
 * - curl's pre-request callback sees the IP the connection actually went to, after DNS,
 *   so a public name that resolves to 127.0.0.1 is caught (and DNS rebinding with it).
 *   It runs after the TCP connect and before the request is sent.
 * - Redirects are followed by hand, so every hop is checked again.
 * - Proxies from the environment are ignored: a proxy would connect for us, unchecked.
 * - The download stops at a size limit and keeps what arrived.
 *
 * No `stream => true`: Guzzle sends streamed requests through its PHP stream handler,
 * which has no curl options, so the address check would not run.
 */
class SafeFetcher
{
    public function get(string $raw, string $accept = '*/*'): FetchResult
    {
        $url = AddressPolicy::assertFetchable($raw);

        for ($hop = 0; ; $hop++) {
            [$status, $location, $contentType, $body] = $this->send($url, $accept);

            if ($status >= 300 && $status < 400 && $location !== '') {
                if ($hop >= config('markly.fetch.max_redirects')) {
                    throw new FetchFailed('too many redirects');
                }
                $url = AddressPolicy::assertFetchable(Url::parse($location, $url)?->toAsciiString() ?? '');

                continue;
            }

            if ($status < 200 || $status >= 300) {
                throw new FetchFailed("upstream responded with {$status}");
            }

            return new FetchResult($url, strtolower(trim($contentType)), $body);
        }
    }

    /** @return array{int, string, string, string} status, Location, Content-Type, body */
    private function send(Url $url, string $accept): array
    {
        $max = config('markly.fetch.max_bytes');
        $sink = new Stream(fopen('php://temp', 'w+'));
        $blocked = null;
        $tooBig = false;
        $head = null;

        try {
            $response = Http::withoutRedirecting()
                ->timeout(config('markly.fetch.timeout'))
                ->connectTimeout(config('markly.fetch.timeout'))
                ->withUserAgent(config('markly.fetch.user_agent'))
                ->accept($accept)
                ->withOptions([
                    'sink' => $sink,
                    'on_headers' => function (ResponseInterface $response) use (&$head) {
                        $head = $response;
                    },
                    // Returning true aborts the transfer.
                    'progress' => function (int $total, int $downloaded) use (&$tooBig, $max) {
                        return $tooBig = $downloaded > $max;
                    },
                    'protocols' => ['http', 'https'],
                    // Never through a proxy, including one from HTTP(S)_PROXY.
                    'proxy' => ['http' => null, 'https' => null, 'no' => ['*']],
                    'curl' => [
                        CURLOPT_PREREQFUNCTION => function ($ch, string $ip, string $localIp, int $port) use (&$blocked) {
                            if (AddressPolicy::isBlockedIp($ip) || ! in_array($port, config('markly.fetch.ports'), true)) {
                                $blocked = "{$ip}:{$port}";

                                return CURL_PREREQFUNC_ABORT;
                            }

                            return CURL_PREREQFUNC_OK;
                        },
                    ],
                ])
                ->get($url->toAsciiString());

            return [$response->status(), $response->header('Location'), $response->header('Content-Type'), substr($response->body(), 0, $max)];
        } catch (ConnectionException|RequestException $e) {
            if ($blocked) {
                throw new BlockedUrl("address {$blocked}", previous: $e);
            }
            if (! $tooBig || ! $head) {
                throw new FetchFailed($e->getMessage(), previous: $e);
            }

            // Cut at the limit: keep the beginning, where <head> is.
            $sink->rewind();

            return [$head->getStatusCode(), $head->getHeaderLine('Location'), $head->getHeaderLine('Content-Type'), $sink->read($max)];
        }
    }
}
