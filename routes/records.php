<?php

use App\Http\Controllers\RecordDownloadController;
use App\Http\Middleware\EnsureTeamMembership;
use Illuminate\Support\Facades\Route;

Route::prefix('{current_team}/b/{project}/y')
    ->middleware(['auth', 'verified', EnsureTeamMembership::class])
    ->name('projects.records.')
    ->group(function (): void {
        Route::get('{record}/attachments/{value}', [RecordDownloadController::class, 'attachment'])
            ->whereNumber('value')->name('attachment');
        Route::get('exports/{batch}/download', [RecordDownloadController::class, 'export'])->name('export.download');
    });
