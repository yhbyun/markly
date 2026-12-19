<?php

use App\Services\Screenshots\ScreenshotFailed;
use App\Services\Screenshots\ScreenshotTaker;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;

/*
 * The screenshot pipeline without Chromium: Process::fake answers for the egress proxy
 * and for the browser, which "writes" its JPEG where the flags say.
 */

beforeEach(function () {
    // Any executable will do: Process::fake answers before it would run.
    config(['markly.screenshot.chromium_path' => PHP_BINARY]);
});

test('chromium runs through the proxy and returns its jpeg', function () {
    fakeBrowser();

    $jpeg = app(ScreenshotTaker::class)->capture('https://example.com/page');

    expect($jpeg)->toBe(FAKE_JPEG);
    Process::assertRan(fn (PendingProcess $process) => in_array('--headless', $process->command, true)
        && in_array('--proxy-server=http://127.0.0.1:4321', $process->command, true)
        && in_array('--proxy-bypass-list=<-loopback>', $process->command, true)
        && in_array('--disable-quic', $process->command, true)
        && str_starts_with($process->environment['XDG_CONFIG_HOME'], storage_path('app/screenshot-'))
        && end($process->command) === 'https://example.com/page');
});

test('a page the proxy blocked fails', function () {
    fakeBrowser("PORT 4321\nBLOCKED example.com\n");

    expect(fn () => app(ScreenshotTaker::class)->capture('https://example.com/'))
        ->toThrow(ScreenshotFailed::class, 'the page itself is blocked by the egress policy');
});

test('a page over the download budget fails', function () {
    fakeBrowser("PORT 4321\nEXCEEDED\n");

    expect(fn () => app(ScreenshotTaker::class)->capture('https://example.com/'))
        ->toThrow(ScreenshotFailed::class, 'the page exceeded the download budget');
});

test('an internal url never starts a browser', function () {
    fakeBrowser();

    expect(fn () => app(ScreenshotTaker::class)->capture('http://169.254.169.254/'))
        ->toThrow(ScreenshotFailed::class);

    Process::assertNothingRan();
});
