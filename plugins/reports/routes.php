<?php

use App\Core\Plugins\PluginHooks;
use App\Http\Middleware\EnsureTeamMembership;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Livewire\Livewire;
use Plugins\Reports\Livewire\ReportDashboard;
use Plugins\Reports\Main;

View::addNamespace('kada-reports', __DIR__.'/resources/views');
Livewire::component('reports.dashboard', ReportDashboard::class);
app(Main::class)->register(app(PluginHooks::class));
Route::middleware(['web', 'auth', 'verified', EnsureTeamMembership::class])
    ->group(function (): void {
        Route::livewire('{current_team}/reports', 'reports.dashboard')->name('reports.dashboard');
    });
