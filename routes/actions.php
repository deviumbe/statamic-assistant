<?php

use Devium\Assistant\Http\WebhookController;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Route;

// Chat apps cannot send a form token; every request is checked with a secret or signature instead.
Route::post('webhook/{channel}', WebhookController::class)
    ->withoutMiddleware([PreventRequestForgery::class, ValidateCsrfToken::class, VerifyCsrfToken::class, 'App\Http\Middleware\VerifyCsrfToken'])
    ->name('devium-assistant.webhook');
