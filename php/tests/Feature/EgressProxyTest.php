<?php

namespace Tests\Feature;

use Symfony\Component\Process\Process;
use Tests\TestCase;

/** The proxy as Chromium sees it: a real process on a real port. */
class EgressProxyTest extends TestCase
{
    public function test_it_refuses_internal_targets_and_reports_them(): void
    {
        $proxy = new Process([PHP_BINARY, 'artisan', 'markly:egress-proxy'], base_path());
        $proxy->start();
        $proxy->waitUntil(fn ($type, $output) => str_contains($output, 'PORT '));
        preg_match('/PORT (\d+)/', $proxy->getOutput(), $m);

        $replies = [];
        foreach ([
            "CONNECT 127.0.0.1:443 HTTP/1.1\r\n\r\n",
            "CONNECT localhost:443 HTTP/1.1\r\n\r\n",
            "CONNECT [::1]:443 HTTP/1.1\r\n\r\n",
            "GET http://169.254.169.254/latest/meta-data/ HTTP/1.1\r\nHost: 169.254.169.254\r\n\r\n",
            "CONNECT example.com:22 HTTP/1.1\r\n\r\n",
        ] as $request) {
            $socket = stream_socket_client("tcp://127.0.0.1:{$m[1]}", $errno, $error, 5);
            fwrite($socket, $request);
            $replies[] = strtok((string) fgets($socket), "\r\n");
            fclose($socket);
        }
        $proxy->stop(1);

        $this->assertSame(array_fill(0, 5, 'HTTP/1.1 403 Forbidden'), $replies);
        foreach (['127.0.0.1', 'localhost', '::1', '169.254.169.254', 'example.com'] as $host) {
            $this->assertStringContainsString("BLOCKED {$host}\n", $proxy->getOutput());
        }
    }
}
