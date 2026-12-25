<?php

use App\Core\Plugins\PluginHooks;
use App\Http\Middleware\EnsureTeamMembership;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Plugins\Connector\Livewire\ConnectorRecord;
use Plugins\Connector\Main;

app(Main::class)->register(app(PluginHooks::class));
Livewire::component('connector.record', ConnectorRecord::class);
Route::middleware(['web', 'auth', 'verified', EnsureTeamMembership::class])
    ->group(function (): void {
        Route::livewire('{current_team}/b/{project}/y/{record}/connector', 'connector.record')->name('connector.record');
    });
