<?php

use App\Services\PageMetaReader;
use Uri\WhatWg\Url;

test('open graph wins and urls resolve against base', function () {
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

    expect($meta->title)->toBe('OG title');
    expect($meta->description)->toBe('Plain description');
    expect($meta->thumbnailUrl)->toBe('https://cdn.example.com/assets/img/cover.png');
    expect($meta->faviconUrl)->toBe('https://cdn.example.com/assets/favicon.svg');
});

test('falls back to the title tag and default favicon and drops script urls', function () {
    $meta = PageMetaReader::parse(
        '<title>Only title</title><meta property="og:image" content="javascript:alert(1)">',
        Url::parse('https://example.com/a/b'),
    );

    expect($meta->title)->toBe('Only title');
    expect($meta->thumbnailUrl)->toBeNull();
    expect($meta->faviconUrl)->toBe('https://example.com/favicon.ico');
});

test('long text is cut with an ellipsis', function () {
    $meta = PageMetaReader::parse('<title>'.str_repeat('가', 400).'</title>', Url::parse('https://example.com'));

    expect(mb_strlen($meta->title))->toBe(300);
    expect($meta->title)->toEndWith('…');
});
