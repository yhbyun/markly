<?php

use App\Support\Fetch\BlockedUrl;
use App\Support\Fetch\SafeFetcher;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

/*
 * Real curl, real socket: the connect-time check is what stops a name that resolves to
 * loopback. "localhost." (trailing dot) gets past the host-name check on purpose.
 */

test('a name that resolves to loopback is stopped before the request is sent', function () {
    Http::allowStrayRequests();
    $port = random_int(20000, 40000);
    $log = tempnam(sys_get_temp_dir(), 'markly');
    $router = tempnam(sys_get_temp_dir(), 'markly').'.php';
    file_put_contents($router, "<?php file_put_contents('{$log}', 'hit', FILE_APPEND); echo 'internal secret';");

    $server = new Process([PHP_BINARY, '-S', "127.0.0.1:{$port}", $router]);
    $server->start();
    $server->waitUntil(fn (string $type, string $output) => str_contains($output, 'started'));
    config(['markly.fetch.ports' => [80, 443, $port]]);

    try {
        app(SafeFetcher::class)->get("http://localhost.:{$port}/");
        $this->fail('the request went through');
    } catch (BlockedUrl $e) {
        expect($e->getMessage())->toContain("127.0.0.1:{$port}");
    } finally {
        $server->stop();
    }

    expect(file_get_contents($log))->toBe('', 'the internal server received a request');
});

test('a big page is cut at the limit and still read', function () {
    Http::allowStrayRequests();
    $port = random_int(20000, 40000);
    $router = tempnam(sys_get_temp_dir(), 'markly').'.php';
    file_put_contents($router, "<?php header('Content-Type: text/html'); echo '<title>Big</title>'; echo str_repeat('x', 5000000);");

    $server = new Process([PHP_BINARY, '-S', "127.0.0.1:{$port}", $router]);
    $server->start();
    $server->waitUntil(fn (string $type, string $output) => str_contains($output, 'started'));

    // Trust loopback here only, to have a server to talk to.
    config([
        'markly.fetch.ports' => [$port],
        'markly.fetch.trusted_ips' => ['127.0.0.1'],
        'markly.fetch.max_bytes' => 100_000,
    ]);

    // A proxy from the environment must not be used: this one doesn't exist.
    putenv('HTTP_PROXY=http://127.0.0.1:9');

    try {
        $result = app(SafeFetcher::class)->get("http://127.0.0.1:{$port}/");
    } finally {
        putenv('HTTP_PROXY');
        $server->stop();
    }

    expect(strlen($result->body))->toBe(100_000);
    expect($result->body)->toStartWith('<title>Big</title>');
    expect($result->contentType)->toStartWith('text/html');
});
