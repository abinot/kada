<?php

use App\Http\Middleware\EnsureTeamMembership;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Livewire\Livewire;
use Modules\Plugins\Livewire\PluginManagerPanel;

Livewire::component('plugins.manager', PluginManagerPanel::class);
View::addNamespace('plugins-manager', __DIR__.'/resources/views');

Route::middleware(['web', 'auth', 'verified', EnsureTeamMembership::class])
    ->prefix('{current_team}')
    ->group(function () {
        Route::livewire('plugins', 'plugins.manager')->name('plugins.manager');
    });
