<?php

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/** One bookmark in full: the search result cuts the summary at 400 characters. */
#[Description('Gets one of the user\'s bookmarks by its id (the number in [#id]), with the full summary and description.')]
#[IsReadOnly]
class GetBookmark extends Tool
{
    public function handle(Request $request): Response
    {
        $data = $request->validate(['id' => ['required', 'integer']]);

        // Through the user's own bookmarks: someone else's id reads as "not found", not "forbidden".
        $bookmark = $request->user()->bookmarks()->with('tags')->find($data['id']);

        if ($bookmark === null) {
            return Response::error("No bookmark #{$data['id']}. Search first and use an id from the results.");
        }

        $tags = $bookmark->tags->pluck('name')->implode(', ') ?: '(none)';

        return Response::text(implode("\n", [
            "[#{$bookmark->id}] {$bookmark->title}",
            "URL: {$bookmark->url}",
            "Tags: {$tags}",
            'Favorite: '.($bookmark->is_favorite ? 'yes' : 'no'),
            "Saved: {$bookmark->created_at->toDateString()}",
            'Description: '.($bookmark->description ?: '(none)'),
            'Summary: '.($bookmark->summary ?: '(no summary yet)'),
        ]));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('The bookmark id, for example 42 for [#42].')->required(),
        ];
    }
}
