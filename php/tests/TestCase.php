<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // No test talks to the internet or starts a browser by accident. Queued jobs don't run
        // either (QUEUE_CONNECTION=null in phpunit.xml): tests that need them call them.
        Http::preventStrayRequests();
        Process::preventStrayProcesses();
    }
}
