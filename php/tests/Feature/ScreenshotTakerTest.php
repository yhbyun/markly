<?php

namespace Tests\Feature;

use App\Services\Screenshots\ScreenshotFailed;
use App\Services\Screenshots\ScreenshotTaker;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The screenshot pipeline without Chromium: Process::fake answers for the egress proxy
 * and for the browser, which "writes" its JPEG where the flags say.
 */
class ScreenshotTakerTest extends TestCase
{
    public const JPEG = "\xFF\xD8\xFF\xE0fake-jpeg";

    protected function setUp(): void
    {
        parent::setUp();

        // Any executable will do: Process::fake answers before it would run.
        config(['markly.screenshot.chromium_path' => PHP_BINARY]);
    }

    /** Fakes the proxy (printing $proxyOutput) and a browser that writes a JPEG. */
    public static function fakeBrowser(string $proxyOutput = "PORT 4321\n"): void
    {
        Process::fake([
            '*markly:egress-proxy*' => Process::describe()->output($proxyOutput),
            '*--headless*' => function (PendingProcess $process) {
                $flag = collect($process->command)->first(fn ($arg) => str_starts_with($arg, '--screenshot='));
                file_put_contents(Str::after($flag, '='), self::JPEG);

                return Process::result();
            },
        ]);
    }

    public function test_chromium_runs_through_the_proxy_and_returns_its_jpeg(): void
    {
        self::fakeBrowser();

        $jpeg = app(ScreenshotTaker::class)->capture('https://example.com/page');

        $this->assertSame(self::JPEG, $jpeg);
        Process::assertRan(fn (PendingProcess $process) => in_array('--headless', $process->command, true)
            && in_array('--proxy-server=http://127.0.0.1:4321', $process->command, true)
            && in_array('--proxy-bypass-list=<-loopback>', $process->command, true)
            && in_array('--disable-quic', $process->command, true)
            && str_starts_with($process->environment['XDG_CONFIG_HOME'], storage_path('app/screenshot-'))
            && end($process->command) === 'https://example.com/page');
    }

    public function test_a_page_the_proxy_blocked_fails(): void
    {
        self::fakeBrowser("PORT 4321\nBLOCKED example.com\n");

        $this->expectExceptionObject(new ScreenshotFailed('the page itself is blocked by the egress policy'));
        app(ScreenshotTaker::class)->capture('https://example.com/');
    }

    public function test_a_page_over_the_download_budget_fails(): void
    {
        self::fakeBrowser("PORT 4321\nEXCEEDED\n");

        $this->expectExceptionObject(new ScreenshotFailed('the page exceeded the download budget'));
        app(ScreenshotTaker::class)->capture('https://example.com/');
    }

    public function test_an_internal_url_never_starts_a_browser(): void
    {
        self::fakeBrowser();

        try {
            app(ScreenshotTaker::class)->capture('http://169.254.169.254/');
            $this->fail('no exception');
        } catch (ScreenshotFailed) {
            Process::assertNothingRan();
        }
    }
}
