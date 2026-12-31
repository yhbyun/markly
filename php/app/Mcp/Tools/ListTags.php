<?php

namespace App\Mcp\Tools;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Lists the user\'s tags with how many bookmarks use each, most used first (at most 50).')]
#[IsReadOnly]
class ListTags extends Tool
{
    public function handle(Request $request): Response
    {
        $tags = $request->user()->tags()
            ->withCount('bookmarks')
            ->orderByDesc('bookmarks_count')
            ->orderBy('name')
            ->limit(50)
            ->get();

        return Response::text($tags->isEmpty()
            ? 'The user has no tags yet.'
            : $tags->map(fn ($tag) => "{$tag->name} ({$tag->bookmarks_count})")->implode(', '));
    }
}
