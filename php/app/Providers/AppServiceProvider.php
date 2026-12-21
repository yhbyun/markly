<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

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

        // Named limiters keep a count each. `throttle:30,1` would count every throttled route
        // under the same key (the user's id), so reading pages used up the screenshot limit.
        RateLimiter::for('bookmarks', fn (Request $request) => Limit::perMinute(60)->by($request->user()->id));
        RateLimiter::for('screenshots', fn (Request $request) => Limit::perMinute(10)->by($request->user()->id));
        RateLimiter::for('meta', fn (Request $request) => Limit::perMinute(30)->by($request->user()->id));
    }
}
