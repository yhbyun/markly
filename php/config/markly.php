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

    // Page screenshots for bookmark thumbnails, taken by headless Chromium in a queued job.
    'screenshot' => [
        // Empty: the first of /usr/bin/chromium, /usr/bin/chromium-browser, /usr/bin/google-chrome.
        'chromium_path' => env('CHROMIUM_PATH'),
        // Only when the worker runs as root, which needs Chromium's --no-sandbox.
        'allow_no_sandbox' => (bool) env('SCREENSHOT_ALLOW_NO_SANDBOX', false),
        'timeout' => 25,
        // Everything Chromium downloads for one page, through the egress proxy.
        'max_bytes' => 64 * 1024 * 1024,
        'max_sockets' => 32,
    ],

    // Model calls cost money per token. Each user gets this many tokens (input plus output)
    // in any 24 hours; past it, questions and page analyses wait.
    'ai' => [
        'tokens_per_day' => (int) env('AI_TOKENS_PER_DAY', 100_000),
    ],
];
