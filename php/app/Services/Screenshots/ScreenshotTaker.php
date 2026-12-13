<?php

namespace App\Services\Screenshots;

use App\Support\Fetch\AddressPolicy;
use App\Support\Fetch\BlockedUrl;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Throwable;

/**
 * Takes a 640×400 JPEG of a page (a 1280×800 window at half scale) with headless Chromium.
 *
 * Chromium's only way to the network is an egress proxy started for this one screenshot
 * (`php artisan markly:egress-proxy`), which checks every address the page touches.
 */
class ScreenshotTaker
{
    private const DEFAULT_CHROMIUM = ['/usr/bin/chromium', '/usr/bin/chromium-browser', '/usr/bin/google-chrome'];

    /** Background services Chromium would otherwise call home with. */
    private const DISABLED_FEATURES = 'DnsOverHttps,HttpsUpgrades,HttpsFirstBalancedModeAutoEnable,MediaRouter,'
        .'OptimizationHints,NetworkTimeServiceQuerying,PreconnectToSearch,LensOverlay,AutofillServerCommunication,Translate';

    /** @return string JPEG bytes */
    public function capture(string $url): string
    {
        try {
            $host = AddressPolicy::assertFetchable($url)->getAsciiHost();
        } catch (BlockedUrl $e) {
            throw new ScreenshotFailed("blocked: {$e->getMessage()}", previous: $e);
        }

        $chromium = $this->chromium();
        $asRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;
        if ($asRoot && ! config('markly.screenshot.allow_no_sandbox')) {
            throw new ScreenshotFailed('Refusing to run Chromium as root without its sandbox. '
                .'Run the worker as another user, or set SCREENSHOT_ALLOW_NO_SANDBOX=1 to accept the risk.');
        }

        $dir = storage_path('app/screenshot-'.Str::random(16));
        File::ensureDirectoryExists($dir);
        $proxy = $this->startProxy();

        try {
            $port = $this->proxyPort($proxy);
            $result = Process::timeout(config('markly.screenshot.timeout'))
                // Chromium writes settings under XDG_CONFIG_HOME and crashes if it can't: some images
                // point it at a root-owned /config. Keep everything in this capture's directory.
                ->env(['XDG_CONFIG_HOME' => $dir, 'XDG_CACHE_HOME' => $dir])
                ->quietly()
                ->run([$chromium, ...$this->flags($dir, $port, $asRoot), $url]);
            $this->stopProxy($proxy);

            $log = $proxy->output();
            if (str_contains($log, "\nBLOCKED {$host}\n")) {
                throw new ScreenshotFailed('the page itself is blocked by the egress policy');
            }
            if (str_contains($log, "\nEXCEEDED")) {
                throw new ScreenshotFailed('the page exceeded the download budget');
            }
            if (! $result->successful()) {
                throw new ScreenshotFailed("Chromium exited with {$result->exitCode()}");
            }

            $jpeg = @file_get_contents("{$dir}/shot.jpeg");
            if ($jpeg === false || ! str_starts_with($jpeg, "\xFF\xD8\xFF")) {
                throw new ScreenshotFailed('Chromium wrote no screenshot');
            }

            return $jpeg;
        } catch (ScreenshotFailed $e) {
            throw $e;
        } catch (Throwable $e) {
            // Timeouts and process errors.
            throw new ScreenshotFailed($e->getMessage(), previous: $e);
        } finally {
            $this->stopProxy($proxy);
            File::deleteDirectory($dir);
        }
    }

    private function chromium(): string
    {
        $configured = trim((string) config('markly.screenshot.chromium_path'));

        foreach ($configured !== '' ? [$configured] : self::DEFAULT_CHROMIUM as $path) {
            if (is_executable($path)) {
                return $path;
            }
        }

        throw new ScreenshotFailed('Chromium not found: set CHROMIUM_PATH');
    }

    private function startProxy(): InvokedProcess
    {
        return Process::path(base_path())->forever()->start([
            PHP_BINARY, 'artisan', 'markly:egress-proxy',
            '--max-bytes='.config('markly.screenshot.max_bytes'),
            '--max-sockets='.config('markly.screenshot.max_sockets'),
        ]);
    }

    /** The contract has no stop(): SIGTERM (15) ends the PHP process, then collect its output. */
    private function stopProxy(InvokedProcess $proxy): void
    {
        if ($proxy->running()) {
            $proxy->signal(15);
            $proxy->wait();
        }
    }

    private function proxyPort(InvokedProcess $proxy): int
    {
        $proxy->waitUntil(fn (string $type, string $output) => str_contains($output, 'PORT '));

        if (! preg_match('/^PORT (\d+)$/m', $proxy->output(), $m)) {
            throw new ScreenshotFailed('the egress proxy did not start: '.$proxy->errorOutput());
        }

        return (int) $m[1];
    }

    /** @return list<string> */
    private function flags(string $dir, int $proxyPort, bool $asRoot): array
    {
        return array_values(array_filter([
            '--headless',
            "--user-data-dir={$dir}/profile",
            // The .jpeg extension makes Chromium write a JPEG: no image library needed.
            "--screenshot={$dir}/shot.jpeg",
            '--window-size=1280,800',
            '--force-device-scale-factor=0.5',
            '--hide-scrollbars',
            "--proxy-server=http://127.0.0.1:{$proxyPort}",
            // Chromium skips the proxy for loopback unless told not to.
            '--proxy-bypass-list=<-loopback>',
            // QUIC and WebRTC would go around an HTTP proxy.
            '--disable-quic',
            '--force-webrtc-ip-handling-policy=disable_non_proxied_udp',
            '--webrtc-ip-handling-policy=disable_non_proxied_udp',
            '--disable-features='.self::DISABLED_FEATURES,
            '--disable-background-networking',
            '--disable-sync',
            '--disable-extensions',
            '--disable-gpu',
            // Containers often give /dev/shm only 64 MB.
            '--disable-dev-shm-usage',
            '--no-first-run',
            '--no-default-browser-check',
            '--no-pings',
            '--mute-audio',
            '--autoplay-policy=user-gesture-required',
            '--lang=ko-KR',
            '--js-flags=--max-old-space-size=256',
            $asRoot ? '--no-sandbox' : null,
        ]));
    }
}
