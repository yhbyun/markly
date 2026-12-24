<?php

use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature', 'Unit');

// A few bytes with a JPEG header: enough for the code that stores and serves screenshots.
const FAKE_JPEG = "\xFF\xD8\xFF\xE0fake-jpeg";

/** Fakes the proxy (printing $proxyOutput) and a browser that writes a JPEG. */
function fakeBrowser(string $proxyOutput = "PORT 4321\n"): void
{
    Process::fake([
        '*markly:egress-proxy*' => Process::describe()->output($proxyOutput),
        '*--headless*' => function (PendingProcess $process) {
            $flag = collect($process->command)->first(fn ($arg) => str_starts_with($arg, '--screenshot='));
            file_put_contents(Str::after($flag, '='), FAKE_JPEG);

            return Process::result();
        },
    ]);
}
