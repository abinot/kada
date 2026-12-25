<?php

use App\Http\Controllers\Api\V1\RecordController;
use App\Http\Controllers\Api\V1\WorkspaceController;
use App\Http\Middleware\AuthenticateApiKey;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.v1.')->middleware(['throttle:120,1', AuthenticateApiKey::class])
    ->scopeBindings()->group(function (): void {
        Route::get('workspaces', [WorkspaceController::class, 'index'])->name('workspaces');
        Route::apiResource('projects.records', RecordController::class);
    });
