<?php

namespace App\Support\Fetch;

use Uri\WhatWg\Url;

final readonly class FetchResult
{
    public function __construct(
        /** Where the page was found, after redirects. */
        public Url $url,
        /** Lowercased, as sent. */
        public string $contentType,
        /** At most `markly.fetch.max_bytes` bytes. */
        public string $body,
    ) {}
}
