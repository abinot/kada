<?php

use App\Core\Plugins\PluginHooks;
use App\Http\Middleware\EnsureTeamMembership;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Plugins\Framework\Livewire\RecordForm;
use Plugins\Framework\Livewire\TemplateManager;
use Plugins\Framework\Main;

app(Main::class)->register(app(PluginHooks::class));
Livewire::component('framework.templates', TemplateManager::class);
Livewire::component('framework.record-form', RecordForm::class);

Route::middleware(['web', 'auth', 'verified', EnsureTeamMembership::class])
    ->prefix('{current_team}')
    ->group(function () {
        Route::livewire('charchoob', 'framework.templates')->name('framework.templates');
        Route::livewire('b/{project}/charchoob', 'framework.record-form')->name('framework.records.create');
        Route::livewire('b/{project}/charchoob/{record}/v', 'framework.record-form')->name('framework.records.edit');
    });
