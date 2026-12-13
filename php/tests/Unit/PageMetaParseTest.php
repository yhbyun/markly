<?php

namespace Tests\Unit;

use App\Services\PageMetaReader;
use PHPUnit\Framework\TestCase;
use Uri\WhatWg\Url;

class PageMetaParseTest extends TestCase
{
    public function test_open_graph_wins_and_urls_resolve_against_base(): void
    {
        $meta = PageMetaReader::parse(<<<'HTML'
            <html><head>
              <base href="https://cdn.example.com/assets/">
              <title>Plain title</title>
              <meta property="og:title" content="  OG   title ">
              <meta name="description" content="Plain description">
              <meta property="og:image" content="img/cover.png">
              <link rel="Shortcut Icon" href="/x.ico">
              <link rel="icon" href="favicon.svg">
            </head></html>
            HTML, Url::parse('https://example.com/post/1'));

        $this->assertSame('OG title', $meta->title);
        $this->assertSame('Plain description', $meta->description);
        $this->assertSame('https://cdn.example.com/assets/img/cover.png', $meta->thumbnailUrl);
        $this->assertSame('https://cdn.example.com/assets/favicon.svg', $meta->faviconUrl);
    }

    public function test_falls_back_to_the_title_tag_and_default_favicon_and_drops_script_urls(): void
    {
        $meta = PageMetaReader::parse(
            '<title>Only title</title><meta property="og:image" content="javascript:alert(1)">',
            Url::parse('https://example.com/a/b'),
        );

        $this->assertSame('Only title', $meta->title);
        $this->assertNull($meta->thumbnailUrl);
        $this->assertSame('https://example.com/favicon.ico', $meta->faviconUrl);
    }

    public function test_long_text_is_cut_with_an_ellipsis(): void
    {
        $meta = PageMetaReader::parse('<title>'.str_repeat('가', 400).'</title>', Url::parse('https://example.com'));

        $this->assertSame(300, mb_strlen($meta->title));
        $this->assertStringEndsWith('…', $meta->title);
    }
}
