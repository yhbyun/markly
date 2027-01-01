<?php

namespace App\Services;

use App\Support\Fetch\SafeFetcher;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Cache;
use Uri\WhatWg\Url;

/** Fetches a page and reads its title, description, preview image and favicon. */
class PageMetaReader
{
    /** Seconds a page's meta is served as it is. */
    public const FRESH = 3600;

    /** Seconds it may be served at all: after FRESH, a request gets it right away and a refresh runs after the response. */
    public const STALE = 86400;

    public function __construct(private SafeFetcher $fetcher) {}

    /**
     * The same URL is read when it's pasted into the form and again when the bookmark is saved,
     * and often by more than one user, so the meta is cached. A page that can't be read throws
     * and nothing is stored, so the next paste tries again.
     */
    public function read(string $url): PageMeta
    {
        // A hash, not the URL: URLs go up to 2048 characters. An array, not the object: the cache
        // unserializes no classes (serializable_classes is false).
        $meta = Cache::flexible('page-meta:'.hash('sha256', $url), [self::FRESH, self::STALE],
            fn () => $this->fetch($url)->jsonSerialize());

        return new PageMeta(...$meta);
    }

    private function fetch(string $url): PageMeta
    {
        $result = $this->fetcher->get($url, 'text/html,application/xhtml+xml;q=0.9,*/*;q=0.5');
        [$final, $contentType] = [$result->url, $result->contentType];

        if (! str_starts_with($contentType, 'text/html') && ! str_starts_with($contentType, 'application/xhtml+xml')) {
            return new PageMeta(
                url: $final->toAsciiString(),
                thumbnailUrl: str_starts_with($contentType, 'image/') ? $final->toAsciiString() : null,
                faviconUrl: self::resolve('/favicon.ico', $final),
            );
        }

        return self::parse(self::toUtf8($result->body, $contentType), $final);
    }

    public static function parse(string $html, Url $pageUrl): PageMeta
    {
        $doc = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');

        $base = ($href = $doc->querySelector('base[href]')?->getAttribute('href'))
            ? (Url::parse($href, $pageUrl) ?? $pageUrl)
            : $pageUrl;

        $meta = function (array $keys) use ($doc): ?string {
            foreach ($keys as $key) {
                $content = $doc->querySelector("meta[property=\"{$key}\"], meta[name=\"{$key}\"]")?->getAttribute('content');
                if (trim((string) $content) !== '') {
                    return $content;
                }
            }

            return null;
        };

        $favicon = null;
        foreach (['icon', 'shortcut icon', 'apple-touch-icon'] as $rel) {
            foreach ($doc->querySelectorAll('link[rel][href]') as $link) {
                $value = implode(' ', preg_split('/\s+/', strtolower(trim($link->getAttribute('rel')))));
                if ($value === $rel && ($favicon = self::resolve($link->getAttribute('href'), $base))) {
                    break 2;
                }
            }
        }

        return new PageMeta(
            url: $pageUrl->toAsciiString(),
            title: self::clean($meta(['og:title', 'twitter:title']) ?? $doc->querySelector('title')?->textContent, 300),
            description: self::clean($meta(['og:description', 'twitter:description', 'description']), 500),
            thumbnailUrl: self::resolve(
                $meta(['og:image', 'og:image:url', 'og:image:secure_url', 'twitter:image', 'twitter:image:src']),
                $base,
            ),
            faviconUrl: $favicon ?? self::resolve('/favicon.ico', $pageUrl),
        );
    }

    /** Header charset first, then <meta charset>, else UTF-8. */
    public static function toUtf8(string $body, string $contentType): string
    {
        $charset = preg_match('/charset=["\']?([\w-]+)/i', $contentType, $m) ? $m[1]
            : (preg_match('/<meta[^>]+charset=["\']?([\w-]+)/i', substr($body, 0, 4096), $m) ? $m[1] : 'UTF-8');

        try {
            return mb_convert_encoding($body, 'UTF-8', $charset);
        } catch (\ValueError) {
            return mb_convert_encoding($body, 'UTF-8', 'UTF-8');
        }
    }

    private static function clean(?string $text, int $max): ?string
    {
        $text = trim(preg_replace('/\s+/u', ' ', (string) $text));

        if ($text === '') {
            return null;
        }

        return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1).'…' : $text;
    }

    /** An absolute http(s) URL, or null for javascript:, data: and the like. */
    private static function resolve(?string $href, Url $base): ?string
    {
        $url = $href === null ? null : Url::parse(trim($href), $base);

        return $url && in_array($url->getScheme(), ['http', 'https'], true) ? $url->toAsciiString() : null;
    }
}
