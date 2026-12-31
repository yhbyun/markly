<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\GetBookmark;
use App\Mcp\Tools\ListTags;
use App\Mcp\Tools\SearchBookmarks;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

/**
 * Markly's bookmarks for an MCP client (Claude Code, an IDE, ...), read only. Every tool works on
 * the bookmarks of the user who owns the token, so the client never names a user.
 */
#[Name('Markly')]
#[Version('1.0.0')]
#[Instructions('Markly is the user\'s bookmark manager. Search the saved bookmarks before answering '
    .'a question about something the user saved or read, and cite bookmarks as [#id] with their URL.')]
class MarklyServer extends Server
{
    protected array $tools = [
        SearchBookmarks::class,
        GetBookmark::class,
        ListTags::class,
    ];
}
