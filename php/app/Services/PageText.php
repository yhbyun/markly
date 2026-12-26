<?php

namespace App\Services;

use App\Support\Fetch\SafeFetcher;
use Dom\HTMLDocument;

/** The readable text of a page, for the summarizer. */
class PageText
{
    /** Characters sent to the model at most; longer pages are cut. */
    public const MAX_CHARS = 12000;

    public function __construct(private SafeFetcher $fetcher) {}

    /** Empty when the page is not HTML or has no text. Throws BlockedUrl or FetchFailed like SafeFetcher. */
    public function read(string $url): string
    {
        $result = $this->fetcher->get($url, 'text/html,application/xhtml+xml;q=0.9');

        if (! str_starts_with($result->contentType, 'text/html') && ! str_starts_with($result->contentType, 'application/xhtml+xml')) {
            return '';
        }

        return self::extract(PageMetaReader::toUtf8($result->body, $result->contentType));
    }

    public static function extract(string $html): string
    {
        $doc = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');

        foreach ($doc->querySelectorAll('script, style, noscript, template, svg, iframe, nav, header, footer, form') as $node) {
            $node->remove();
        }

        // textContent joins blocks with no space ("end.Next"), so put one after each block element.
        foreach ($doc->querySelectorAll('p, div, li, br, h1, h2, h3, h4, h5, h6, td, th, tr, pre, blockquote, section, article, dt, dd') as $node) {
            $node->after(' ');
        }

        // Most articles sit in <main> or <article>; fall back to the whole body.
        $root = $doc->querySelector('main') ?? $doc->querySelector('article') ?? $doc->body;
        $text = trim(preg_replace('/\s+/u', ' ', (string) $root?->textContent));

        return mb_strlen($text) > self::MAX_CHARS ? mb_substr($text, 0, self::MAX_CHARS) : $text;
    }
}
