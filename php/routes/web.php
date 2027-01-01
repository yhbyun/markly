<?php

use App\Http\Controllers\Api\AccessTokenController;
use App\Http\Controllers\Api\AiUsageController;
use App\Http\Controllers\Api\AskController;
use App\Http\Controllers\Api\BookmarkController;
use App\Http\Controllers\Api\PageMetaController;
use App\Http\Controllers\Api\TagController;
use App\Http\Controllers\Auth\GoogleController;
use App\Http\Controllers\Auth\RegistrationController;
use App\Http\Controllers\Auth\SessionController;
use App\Http\Controllers\DigestController;
use App\Http\Controllers\ShareController;
use App\Http\Controllers\SlackController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

Route::middleware('guest')->group(function () {
    Route::get('/login', [SessionController::class, 'create'])->name('login');
    Route::get('/signup', [RegistrationController::class, 'create']);
    Route::get('/auth/google/redirect', [GoogleController::class, 'redirect']);
    Route::get('/auth/google/callback', [GoogleController::class, 'callback']);

    // Only the credential-checking endpoints are throttled, per IP.
    Route::middleware('throttle:20,1')->group(function () {
        Route::post('/login', [SessionController::class, 'store']);
        Route::post('/signup', [RegistrationController::class, 'store']);
    });
});

Route::middleware('auth')->group(function () {
    Route::inertia('/', 'Dashboard');
    Route::post('/logout', [SessionController::class, 'destroy']);

    // JSON API for the dashboard, on the same session and CSRF protection as the pages.
    Route::prefix('api')->group(function () {
        Route::get('/bookmarks', [BookmarkController::class, 'index']);
        Route::post('/bookmarks', [BookmarkController::class, 'store'])->middleware('throttle:bookmarks');
        Route::get('/bookmarks/{bookmark}', [BookmarkController::class, 'show']);
        Route::patch('/bookmarks/{bookmark}', [BookmarkController::class, 'update']);
        Route::delete('/bookmarks/{bookmark}', [BookmarkController::class, 'destroy']);
        Route::post('/bookmarks/{bookmark}/favorite', [BookmarkController::class, 'toggleFavorite']);
        Route::post('/bookmarks/{bookmark}/screenshot', [BookmarkController::class, 'retryScreenshot'])
            ->middleware('throttle:screenshots');
        // Each analysis is two paid model calls, made by a queue worker.
        Route::post('/bookmarks/{bookmark}/analysis', [BookmarkController::class, 'analyze'])
            ->middleware('throttle:analyses');
        Route::delete('/bookmarks/{bookmark}/suggested-tags', [BookmarkController::class, 'dismissSuggestions']);
        Route::get('/tags', [TagController::class, 'index']);
        // One question can take several paid model calls (a tool round trip each).
        Route::post('/ask', [AskController::class, 'store'])->middleware('throttle:asks');
        Route::post('/ask/queued', [AskController::class, 'queue'])->middleware('throttle:asks');
        Route::get('/ai/usage', [AiUsageController::class, 'show']);
        Route::patch('/digest', [DigestController::class, 'update']);
        Route::put('/slack', [SlackController::class, 'update']);
        Route::delete('/slack', [SlackController::class, 'destroy']);
        Route::post('/slack/test', [SlackController::class, 'test'])->middleware('throttle:5,1');
        Route::post('/meta', [PageMetaController::class, 'store'])->middleware('throttle:meta');
        // Tokens for MCP clients (routes/ai.php).
        Route::get('/tokens', [AccessTokenController::class, 'index']);
        Route::post('/tokens', [AccessTokenController::class, 'store'])->middleware('throttle:tokens');
        Route::delete('/tokens/{token}', [AccessTokenController::class, 'destroy'])->whereNumber('token');
    });
});

// The unsubscribe link in the digest mail works signed out; the signature stands in for a login.
Route::middleware(['signed', 'throttle:20,1'])->group(function () {
    Route::get('/digest/unsubscribe/{user}', [DigestController::class, 'show'])->name('digest.unsubscribe');
    Route::post('/digest/unsubscribe/{user}', [DigestController::class, 'destroy']);
});

Route::get('/s/{token}', [ShareController::class, 'show'])->where('token', '[A-Za-z0-9]{22}');

// Screenshots live on the private local disk and are served by name. The name is random and
// changes with every capture, so a URL can be cached forever.
Route::get('/thumbnails/{file}', function (string $file) {
    $path = "thumbnails/{$file}";
    abort_unless(Storage::exists($path), 404);

    return Storage::response($path, headers: [
        'Content-Type' => 'image/jpeg',
        'Cache-Control' => 'public, max-age=31536000, immutable',
        'X-Content-Type-Options' => 'nosniff',
    ]);
})->where('file', '[A-Za-z0-9]{22}\\.jpg');
