<?php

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
});
