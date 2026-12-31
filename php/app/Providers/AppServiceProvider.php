<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\DevCommands;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Inertia\ExceptionResponse;
use Inertia\Inertia;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // The frontend reads a bookmark at the top level, not under "data".
        JsonResource::withoutWrapping();

        // `composer dev` runs a worker for the default queue only. Broadcasts and answers have
        // queues of their own, listed first so they never wait behind a screenshot or an analysis.
        DevCommands::artisan('queue:listen --queue=broadcasts,asks,default --tries=1 --timeout=0', 'queue');

        // Pages show errors with the shared frontend's Error page, with the asset version and
        // shared props a normal page gets. Local 500s keep Laravel's debug page; JSON stays JSON.
        Inertia::handleExceptionsUsing(function (ExceptionResponse $response) {
            $status = $response->statusCode();
            $request = $response->request;
            if ($request->expectsJson() || $request->is('api/*') || ! in_array($status, [403, 404, 419, 429, 500, 503])
                || ($status === 500 && app()->hasDebugModeEnabled())) {
                return null;
            }

            $e = $response->exception;

            return $response->render('Error', ['error' => [
                'status' => $status,
                'message' => $e instanceof HttpExceptionInterface && $e->getMessage() !== '' ? $e->getMessage() : '',
            ]])->withSharedData();
        });

        // Named limiters keep a count each. `throttle:30,1` would count every throttled route
        // under the same key (the user's id), so reading pages used up the screenshot limit.
        RateLimiter::for('bookmarks', fn (Request $request) => Limit::perMinute(60)->by($request->user()->id));
        RateLimiter::for('screenshots', fn (Request $request) => Limit::perMinute(10)->by($request->user()->id));
        RateLimiter::for('meta', fn (Request $request) => Limit::perMinute(30)->by($request->user()->id));
        // Each analysis is two paid model calls.
        RateLimiter::for('analyses', fn (Request $request) => Limit::perMinute(10)->by($request->user()->id));
        // One question is up to five model calls.
        RateLimiter::for('asks', fn (Request $request) => Limit::perMinute(10)->by($request->user()->id));
        // MCP tools only read the database: no model calls, so a looser limit.
        RateLimiter::for('mcp', fn (Request $request) => Limit::perMinute(60)->by($request->user()->id));
        RateLimiter::for('tokens', fn (Request $request) => Limit::perMinute(10)->by($request->user()->id));
    }
}
