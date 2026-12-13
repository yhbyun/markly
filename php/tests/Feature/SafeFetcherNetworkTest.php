<?php

namespace Tests\Feature;

use App\Support\Fetch\BlockedUrl;
use App\Support\Fetch\SafeFetcher;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Real curl, real socket: the connect-time check is what stops a name that resolves to
 * loopback. "localhost." (trailing dot) gets past the host-name check on purpose.
 */
class SafeFetcherNetworkTest extends TestCase
{
    public function test_a_name_that_resolves_to_loopback_is_stopped_before_the_request_is_sent(): void
    {
        Http::allowStrayRequests();
        $port = random_int(20000, 40000);
        $log = tempnam(sys_get_temp_dir(), 'markly');
        $router = tempnam(sys_get_temp_dir(), 'markly').'.php';
        file_put_contents($router, "<?php file_put_contents('{$log}', 'hit', FILE_APPEND); echo 'internal secret';");

        $server = new Process([PHP_BINARY, '-S', "127.0.0.1:{$port}", $router]);
        $server->start();
        usleep(300_000);
        config(['markly.fetch.ports' => [80, 443, $port]]);

        try {
            app(SafeFetcher::class)->get("http://localhost.:{$port}/");
            $this->fail('the request went through');
        } catch (BlockedUrl $e) {
            $this->assertStringContainsString("127.0.0.1:{$port}", $e->getMessage());
        } finally {
            $server->stop();
        }

        $this->assertSame('', file_get_contents($log), 'the internal server received a request');
    }

    public function test_a_big_page_is_cut_at_the_limit_and_still_read(): void
    {
        Http::allowStrayRequests();
        $port = random_int(20000, 40000);
        $router = tempnam(sys_get_temp_dir(), 'markly').'.php';
        file_put_contents($router, "<?php header('Content-Type: text/html'); echo '<title>Big</title>'; echo str_repeat('x', 5000000);");

        $server = new Process([PHP_BINARY, '-S', "127.0.0.1:{$port}", $router]);
        $server->start();
        usleep(300_000);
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

        $this->assertSame(100_000, strlen($result->body));
        $this->assertStringStartsWith('<title>Big</title>', $result->body);
        $this->assertStringStartsWith('text/html', $result->contentType);
    }
}
