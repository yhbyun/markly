<?php

use App\Mcp\Servers\MarklyServer;
use Laravel\Mcp\Facades\Mcp;

// For MCP clients such as Claude Code. Each request carries a personal access token
// (Authorization: Bearer ...) that the user created in Markly; there is no session here.
Mcp::web('/mcp', MarklyServer::class)->middleware(['auth:sanctum', 'throttle:mcp']);
