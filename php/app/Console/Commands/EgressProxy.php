<?php

namespace App\Console\Commands;

use App\Support\Fetch\AddressPolicy;
use App\Support\Fetch\BlockedUrl;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * The only way out for the screenshot browser. Chromium runs with --proxy-server pointing
 * here, and every connection it opens (page, images, scripts, redirects) is checked against
 * the same address policy as the metadata fetcher before the proxy connects for it.
 *
 * Listens on 127.0.0.1 on a free port and prints "PORT <n>" first. Accepts CONNECT tunnels
 * (https) and absolute-URI requests (http). Prints "BLOCKED <host>" for every refused target
 * and "EXCEEDED" when the byte budget runs out, then cuts every connection. Runs until killed.
 *
 * One process per screenshot, started by ScreenshotTaker. A single stream_select() loop;
 * connecting upstream blocks the loop for at most a few seconds, fine for one page.
 */
#[Signature('markly:egress-proxy {--max-bytes=67108864} {--max-sockets=32}')]
#[Description('Run the SSRF-checking proxy for one screenshot')]
class EgressProxy extends Command
{
    private const HOP_BY_HOP = ['connection', 'keep-alive', 'proxy-connection', 'proxy-authorization',
        'proxy-authenticate', 'te', 'trailer', 'transfer-encoding', 'upgrade'];

    /** @var array<int, array{client: resource, upstream: ?resource, head: string}> */
    private array $conns = [];

    private int $bytes = 0;

    private bool $exceeded = false;

    public function handle(): int
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if (! $server) {
            $this->error("listen failed: {$error}");

            return self::FAILURE;
        }
        stream_set_blocking($server, false);
        $this->line('PORT '.parse_url('tcp://'.stream_socket_get_name($server, false), PHP_URL_PORT));

        while (true) {
            $read = [$server];
            foreach ($this->conns as $conn) {
                $read[] = $conn['client'];
                if ($conn['upstream']) {
                    $read[] = $conn['upstream'];
                }
            }
            $write = $except = null;
            if (stream_select($read, $write, $except, 30) === false) {
                return self::FAILURE;
            }

            foreach ($read as $stream) {
                if ($stream === $server) {
                    $this->accept($server);
                } else {
                    $this->readFrom($stream);
                }
            }
        }
    }

    /** @param resource $server */
    private function accept($server): void
    {
        $client = @stream_socket_accept($server, 0);
        if (! $client) {
            return;
        }
        if ($this->exceeded || count($this->conns) >= (int) $this->option('max-sockets')) {
            fclose($client);

            return;
        }
        stream_set_blocking($client, false);
        $this->conns[(int) $client] = ['client' => $client, 'upstream' => null, 'head' => ''];
    }

    /** @param resource $stream */
    private function readFrom($stream): void
    {
        $id = $this->connectionOf($stream);
        if ($id === null) {
            return;
        }
        $conn = &$this->conns[$id];
        $data = fread($stream, 65536);

        if ($data === '' || $data === false) {
            $this->close($id);

            return;
        }

        // Still reading the request head from the browser.
        if (! $conn['upstream']) {
            $conn['head'] .= $data;
            if (strlen($conn['head']) > 65536) {
                $this->close($id);
            } elseif (str_contains($conn['head'], "\r\n\r\n")) {
                $this->open($id);
            }

            return;
        }

        if (! $this->count(strlen($data))) {
            return;
        }
        $to = $stream === $conn['client'] ? $conn['upstream'] : $conn['client'];
        if (! $this->writeAll($to, $data)) {
            $this->close($id);
        }
    }

    private function open(int $id): void
    {
        $conn = &$this->conns[$id];
        [$head, $rest] = explode("\r\n\r\n", $conn['head'], 2);
        $lines = explode("\r\n", $head);
        [$method, $target, $version] = array_pad(explode(' ', array_shift($lines), 3), 3, 'HTTP/1.1');

        if (strcasecmp($method, 'CONNECT') === 0) {
            // CONNECT example.com:443 or CONNECT [2001:db8::1]:443
            if (! preg_match('/^(\[[^\]]+\]|[^:]+):(\d+)$/', $target, $m)) {
                $this->reply($id, '400 Bad Request');

                return;
            }
            if (! $upstream = $this->connect($id, trim($m[1], '[]'), (int) $m[2])) {
                return;
            }
            $conn['upstream'] = $upstream;
            $this->writeAll($conn['client'], "HTTP/1.1 200 Connection Established\r\n\r\n");
            if ($rest !== '') {
                $this->writeAll($upstream, $rest);
            }

            return;
        }

        // Plain http: GET http://host:port/path HTTP/1.1
        $url = parse_url($target);
        if (($url['scheme'] ?? '') !== 'http' || empty($url['host'])) {
            $this->reply($id, '400 Bad Request');

            return;
        }
        if (! $upstream = $this->connect($id, trim($url['host'], '[]'), $url['port'] ?? 80)) {
            return;
        }
        $conn['upstream'] = $upstream;

        $headers = array_filter($lines, fn (string $line) => ! in_array(
            strtolower(trim(strstr($line, ':', true) ?: '')), self::HOP_BY_HOP, true));
        $path = ($url['path'] ?? '/').(isset($url['query']) ? '?'.$url['query'] : '');
        $this->writeAll($upstream, implode("\r\n", ["{$method} {$path} {$version}", ...$headers, 'Connection: close'])."\r\n\r\n".$rest);
    }

    /** Checks the target and connects to the address that was checked. @return resource|null */
    private function connect(int $id, string $host, int $port)
    {
        try {
            $ip = $this->resolve($host, $port);
        } catch (BlockedUrl) {
            $this->line("BLOCKED {$host}");
            $this->reply($id, '403 Forbidden');

            return null;
        }

        $address = str_contains($ip, ':') ? "[{$ip}]:{$port}" : "{$ip}:{$port}";
        $upstream = @stream_socket_client("tcp://{$address}", $errno, $error, 10);
        if (! $upstream) {
            $this->reply($id, '502 Bad Gateway');

            return null;
        }
        stream_set_blocking($upstream, false);

        return $upstream;
    }

    /** Every address the name has must be public; we then connect to one of those. */
    private function resolve(string $host, int $port): string
    {
        if (! in_array($port, config('markly.fetch.ports'), true)) {
            throw new BlockedUrl("port {$port}");
        }
        $host = rtrim(strtolower($host), '.');
        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            throw new BlockedUrl($host);
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP)
            ? [$host]
            : [...(gethostbynamel($host) ?: []), ...array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6')];

        if ($ips === [] || array_filter($ips, AddressPolicy::isBlockedIp(...)) !== []) {
            throw new BlockedUrl($host);
        }

        return $ips[0];
    }

    /** Adds to the byte budget; false (and every connection cut) once it is spent. */
    private function count(int $bytes): bool
    {
        $this->bytes += $bytes;
        if ($this->bytes <= (int) $this->option('max-bytes')) {
            return true;
        }
        if (! $this->exceeded) {
            $this->exceeded = true;
            $this->line('EXCEEDED');
        }
        foreach (array_keys($this->conns) as $id) {
            $this->close($id);
        }

        return false;
    }

    private function reply(int $id, string $status): void
    {
        $this->writeAll($this->conns[$id]['client'], "HTTP/1.1 {$status}\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        $this->close($id);
    }

    /** @param resource $stream */
    private function writeAll($stream, string $data): bool
    {
        stream_set_blocking($stream, true);
        for ($written = 0; $written < strlen($data); $written += $n) {
            $n = @fwrite($stream, substr($data, $written));
            if ($n === false || $n === 0) {
                return false;
            }
        }
        stream_set_blocking($stream, false);

        return true;
    }

    /** @param resource $stream */
    private function connectionOf($stream): ?int
    {
        foreach ($this->conns as $id => $conn) {
            if ($conn['client'] === $stream || $conn['upstream'] === $stream) {
                return $id;
            }
        }

        return null;
    }

    private function close(int $id): void
    {
        if (! isset($this->conns[$id])) {
            return;
        }
        @fclose($this->conns[$id]['client']);
        if ($this->conns[$id]['upstream']) {
            @fclose($this->conns[$id]['upstream']);
        }
        unset($this->conns[$id]);
    }
}
