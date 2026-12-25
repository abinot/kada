<?php

use Illuminate\Http\Response;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])->group(function (): void {
    Route::livewire('notifications', 'pages::notifications.index')->name('notifications.index');
});

Route::get('notifications-worker.js', fn (): Response => response()->view('notifications.worker', [], 200, [
    'Content-Type' => 'application/javascript; charset=utf-8',
    'Cache-Control' => 'no-cache',
]))->name('notifications.worker');
