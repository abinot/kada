<?php

use App\Core\Plugins\PluginManager;
use App\Core\Plugins\PluginRecordData;
use App\Enums\PluginScope;
use App\Models\Plugin;
use App\Models\Project;
use App\Models\Record;
use App\Models\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Modules\Plugins\Livewire\PluginManagerPanel;

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/kada-local-'.Str::uuid();
    config(['kada.plugins_path' => $this->root]);
});

afterEach(function () {
    File::deleteDirectory($this->root);
});

/** @param array<string, mixed> $attributes */
function stageTrustedPlugin(array $attributes = []): void
{
    $directory = config('kada.plugins_path').'/trusted';
    File::ensureDirectoryExists($directory);
    $manifest = $attributes + [
        'id' => 'trusted', 'name' => 'بستهٔ محلی', 'type' => 'plugin', 'version' => '1.0.0', 'scopes' => ['team'],
        'permissions' => ['old.read'], 'settings' => ['limit' => ['label' => 'تعداد', 'type' => 'integer', 'min' => 1, 'max' => 6, 'default' => 3]],
    ];
    File::put($directory.'/plugin.json', json_encode($manifest, JSON_THROW_ON_ERROR));
}

it('installs only staged local slugs, validates Persian settings and upgrades disabled activations and owned data once', function () {
    stageTrustedPlugin();
    $user = User::factory()->create();
    $this->actingAs($user);
    $page = Livewire::test(PluginManagerPanel::class)->assertSee('نصب بستهٔ محلی');
    $this->assertDatabaseMissing('plugins', ['slug' => 'trusted']);
    $page->call('installLocal', '../trusted')->assertSee('نصب یا به‌روزرسانی انجام نشد');
    $this->assertDatabaseMissing('plugins', ['slug' => 'trusted']);

    $page->call('installLocal', 'trusted')->call('openSettings', 'trusted')->assertSee('تعداد')
        ->assertSet('settings.limit', 3)->set('settings.limit', 10)->call('saveSettings')
        ->assertHasErrors(['settings.limit'])->assertSee('بیشینهٔ مجاز')
        ->set('settings.limit', '4')->call('saveSettings')->assertHasNoErrors()
        ->call('toggleActivation', 'trusted');
    $installed = Plugin::query()->where('slug', 'trusted')->sole();
    $activation = $installed->activations()->sole();
    $record = Record::factory()->create();
    $data = app(PluginRecordData::class);
    $data->set($record, 'trusted', 'old', 'محلی');
    $data->set($record, 'other', 'old', 'دیگر');
    stageTrustedPlugin([
        'version' => '2.0.0', 'permissions' => ['new.send'],
        'settings' => ['count' => ['type' => 'integer'], 'display' => ['type' => 'boolean', 'default' => true]],
        'upgrades' => ['2.0.0' => ['settings' => ['max_count' => 'count'], 'record_values' => ['old' => 'new']],
            '1.5.0' => ['settings' => ['limit' => 'max_count']]],
    ]);
    $page->call('refreshPlugins')->assertSee('ارتقا به 2.0.0');
    expect($installed->fresh()->version)->toBe('1.0.0');
    $page->call('installLocal', 'trusted', true)->assertSet('error', '');
    $activation->refresh();

    expect($installed->fresh()->version)->toBe('2.0.0');
    expect($activation->settings)->toBe(['count' => 4, 'display' => true]);
    expect($activation->enabled)->toBeFalse();
    expect($activation->permissions)->toBeNull();
    expect($data->get($record, 'trusted', 'new'))->toBe('محلی');
    expect($data->get($record, 'other', 'old'))->toBe('دیگر');
    expect(fn () => app(PluginManager::class)->installLocal('trusted', true))->toThrow(InvalidArgumentException::class);
    stageTrustedPlugin();
    expect(fn () => app(PluginManager::class)->sync())->toThrow(InvalidArgumentException::class);
    expect($installed->fresh()->version)->toBe('2.0.0');
});

it('rolls back upgrade data on conflicting keys and keeps existing settings and grants', function () {
    stageTrustedPlugin();
    $manager = app(PluginManager::class);
    $plugin = $manager->installLocal('trusted');
    $activation = $manager->activate('trusted', PluginScope::Team, 1, ['limit' => 4], ['old.read']);
    $record = Record::factory()->create();
    $data = app(PluginRecordData::class);
    $data->set($record, 'trusted', 'old', 'first');
    $data->set($record, 'trusted', 'new', 'second');
    stageTrustedPlugin(['version' => '2.0.0', 'upgrades' => ['2.0.0' => ['record_values' => ['old' => 'temp', 'temp' => 'new']]]]);

    expect(fn () => $manager->installLocal('trusted', true))->toThrow(InvalidArgumentException::class);
    expect($data->all($record, 'trusted'))->toMatchArray(['old' => 'first', 'new' => 'second']);
    expect($plugin->fresh()->version)->toBe('1.0.0');
    expect($activation->fresh()->settings)->toBe(['limit' => 4]);
    expect($activation->fresh()->permissions)->toBe(['old.read']);
});

it('rejects unsupported schema keys and foreign project settings at the manager boundary', function () {
    $project = Project::factory()->create();
    $foreign = Project::factory()->create();
    stageTrustedPlugin(['settings' => ['project' => ['type' => 'project', 'required' => true]]]);
    $manager = app(PluginManager::class);
    $plugin = $manager->installLocal('trusted');

    expect(fn () => $manager->activate('trusted', PluginScope::Team, $project->team_id, ['project' => $project->uuid, 'unexpected' => 1]))
        ->toThrow(ValidationException::class);
    expect(fn () => $manager->activate('trusted', PluginScope::Team, $project->team_id, ['project' => $foreign->uuid]))
        ->toThrow(ValidationException::class);
    $this->assertDatabaseMissing('plugin_activations', ['plugin_id' => $plugin->id]);
});

it('rechecks team management rights on hydrated actions', function () {
    stageTrustedPlugin();
    $user = User::factory()->create();
    $this->actingAs($user);
    $panel = Livewire::test(PluginManagerPanel::class);
    $user->currentTeam->members()->updateExistingPivot($user->id, ['role' => 'member']);

    $panel->call('installLocal', 'trusted')->assertForbidden();
    $this->assertDatabaseMissing('plugins', ['slug' => 'trusted']);
});
