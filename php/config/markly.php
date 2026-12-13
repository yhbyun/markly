<?php

return [
    // Outgoing requests to user-supplied URLs (page metadata now, screenshots later).
    'fetch' => [
        'ports' => [80, 443, 8080, 8443],
        // Addresses allowed even inside the blocked ranges. Empty in production; tests use it
        // to talk to a local server.
        'trusted_ips' => [],
        'timeout' => 5,
        'max_bytes' => 2 * 1024 * 1024,
        'max_redirects' => 3,
        'user_agent' => 'Mozilla/5.0 (compatible; MarklyBot/1.0; +bookmark metadata fetcher)',
    ],
];
