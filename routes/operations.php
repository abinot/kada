<?php

use App\Http\Controllers\ProjectRealtimeController;
use App\Http\Controllers\WorkspaceBackupController;
use App\Http\Middleware\EnsureTeamMembership;
use Illuminate\Support\Facades\Route;

Route::prefix('{current_team}')->middleware(['auth', 'verified'])->group(function (): void {
    Route::get('backups', [WorkspaceBackupController::class, 'index'])
        ->middleware(EnsureTeamMembership::class.':admin')->name('backups.index');

    Route::middleware(EnsureTeamMembership::class.':owner')->group(function (): void {
        Route::post('backups', [WorkspaceBackupController::class, 'store'])->middleware('throttle:5,1,backups')->name('backups.store');
        Route::post('backups/restore', [WorkspaceBackupController::class, 'restore'])->middleware('throttle:5,1,backups')->name('backups.restore');
        Route::post('backups/{backup}/restore', [WorkspaceBackupController::class, 'recover'])->whereUuid('backup')->middleware('throttle:5,1,backups')->name('backups.recover');
        Route::get('backups/{backup}', [WorkspaceBackupController::class, 'download'])->whereUuid('backup')->name('backups.download');
        Route::delete('backups/{backup}', [WorkspaceBackupController::class, 'destroy'])->whereUuid('backup')->name('backups.destroy');
    });

    Route::middleware([EnsureTeamMembership::class, 'throttle:120,1,realtime'])->group(function (): void {
        Route::get('b/{project}/realtime', [ProjectRealtimeController::class, 'show'])->name('projects.realtime');
        Route::post('b/{project}/realtime/auth', [ProjectRealtimeController::class, 'authorizeSocket'])->name('projects.realtime.auth');
    });
});
