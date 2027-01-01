<?php

namespace App\Mcp\Tools;

use App\Ai\Tools\SearchBookmarks as AgentSearch;
use App\Models\Bookmark;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/** The ask agent's search tool, over MCP: the same query and the same text per bookmark. */
#[Description('Searches the user\'s saved bookmarks by meaning and by words (title, description, summary, URL) '
    .'and, optionally, by one tag. Returns at most 8 bookmarks, best match first.')]
#[IsReadOnly]
class SearchBookmarks extends Tool
{
    public function handle(Request $request): Response
    {
        $data = $request->validate([
            'query' => ['present', 'nullable', 'string', 'max:200'],
            'tag' => ['nullable', 'string', 'max:50'],
        ], [
            'query.present' => 'Pass "query": what to look for, or an empty string to list by tag alone.',
        ]);

        $bookmarks = AgentSearch::search($request->user(), (string) $data['query'], (string) ($data['tag'] ?? ''));

        return Response::text($bookmarks->isEmpty()
            ? 'No bookmarks matched.'
            : $bookmarks->map(fn (Bookmark $b) => AgentSearch::describe($b))->implode("\n\n"));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()
                ->description('What to look for, in words or a short phrase in any language. An empty string matches every bookmark, so it can be used with a tag alone.')
                ->required(),
            'tag' => $schema->string()->description('Only bookmarks with this tag, for example "php".'),
        ];
    }
}
