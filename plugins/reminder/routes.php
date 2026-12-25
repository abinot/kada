<?php

use App\Http\Middleware\EnsureTeamMembership;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Plugins\Reminder\Livewire\ReminderDashboard;
use Plugins\Reminder\Livewire\ReminderPanel;

Livewire::component('reminder.record', ReminderPanel::class);
Livewire::component('reminder.dashboard', ReminderDashboard::class);

Route::middleware(['web', 'auth', 'verified', EnsureTeamMembership::class])
    ->prefix('{current_team}')
    ->group(function () {
        Route::livewire('b/{project}/y/{record}/yad-avar', 'reminder.record')
            ->name('reminder.record');
    });
