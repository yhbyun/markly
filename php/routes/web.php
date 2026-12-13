<?php

use App\Http\Controllers\Api\BookmarkController;
use App\Http\Controllers\Api\PageMetaController;
use App\Http\Controllers\Api\TagController;
use App\Http\Controllers\Auth\GoogleController;
use App\Http\Controllers\Auth\RegistrationController;
use App\Http\Controllers\Auth\SessionController;
use Illuminate\Support\Facades\Route;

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
        Route::post('/bookmarks', [BookmarkController::class, 'store'])->middleware('throttle:60,1');
        Route::get('/bookmarks/{bookmark}', [BookmarkController::class, 'show']);
        Route::patch('/bookmarks/{bookmark}', [BookmarkController::class, 'update']);
        Route::delete('/bookmarks/{bookmark}', [BookmarkController::class, 'destroy']);
        Route::post('/bookmarks/{bookmark}/favorite', [BookmarkController::class, 'toggleFavorite']);
        Route::get('/tags', [TagController::class, 'index']);
        Route::post('/meta', [PageMetaController::class, 'store'])->middleware('throttle:30,1');
    });
});
