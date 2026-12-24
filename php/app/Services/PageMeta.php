<?php

namespace App\Services;

use JsonSerializable;

/** What a page says about itself. Matches `PageMeta` in resources/js/api.ts. */
final readonly class PageMeta implements JsonSerializable
{
    public function __construct(
        public string $url,
        public ?string $title = null,
        public ?string $description = null,
        public ?string $thumbnailUrl = null,
        public ?string $faviconUrl = null,
    ) {}

    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }
}
