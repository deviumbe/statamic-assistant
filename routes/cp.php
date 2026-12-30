<?php

use Devium\Assistant\Http\ChatController;
use Devium\Assistant\Http\ChatAppsController;
use Devium\Assistant\Http\ConnectionController;
use Illuminate\Support\Facades\Route;
use Statamic\Http\Middleware\CP\RequireElevatedSession;

Route::prefix('assistant')->name('devium-assistant.')->middleware('can:use devium assistant')->group(function () {
    Route::get('/', [ChatController::class, 'page'])->name('page');
    Route::get('conversations', [ChatController::class, 'index'])->name('index');
    Route::post('send', [ChatController::class, 'send'])->name('send');
    Route::get('links', [ChatController::class, 'links'])->name('links');
    Route::post('links/{channel}', [ChatController::class, 'link'])->name('link');
    Route::delete('links/{channel}', [ChatController::class, 'unlink'])->name('unlink');
    Route::get('conversations/{id}', [ChatController::class, 'show'])->name('show');
    Route::delete('conversations/{id}', [ChatController::class, 'destroy'])->name('destroy');
    Route::post('conversations/{id}/changes/{change}/{action}', [ChatController::class, 'change'])->whereIn('action', ['apply', 'undo', 'dismiss'])->name('change');
});

// Super users only (checked in the controller); changes ask for the password again.
Route::prefix('assistant/connection')->name('devium-assistant.connection.')->group(function () {
    Route::get('/', [ConnectionController::class, 'show'])->name('show');
    Route::post('/', [ConnectionController::class, 'update'])->middleware([RequireElevatedSession::class, 'throttle:10,1'])->name('update');
    Route::delete('{provider}', [ConnectionController::class, 'destroy'])->middleware(RequireElevatedSession::class)->name('destroy');
});

Route::prefix('assistant/chat-apps')->name('devium-assistant.chat-apps.')->group(function () {
    Route::get('/', [ChatAppsController::class, 'show'])->name('show');
    Route::post('{app}', [ChatAppsController::class, 'update'])->middleware([RequireElevatedSession::class, 'throttle:10,1'])->name('update');
    Route::delete('{app}', [ChatAppsController::class, 'destroy'])->middleware(RequireElevatedSession::class)->name('destroy');
});
