<?php

use App\Core\Plugins\PluginManifest;
use App\Core\Plugins\PluginRegistry;
use App\Enums\PluginScope;
use App\Enums\PluginType;
use App\Models\Plugin;
use App\Models\PluginActivation;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    $this->tempRoot = sys_get_temp_dir().'/kada-plugin-test-'.uniqid();
    $this->modulesPath = $this->tempRoot.'/modules';
    $this->pluginsPath = $this->tempRoot.'/plugins';
    File::ensureDirectoryExists($this->modulesPath);
    File::ensureDirectoryExists($this->pluginsPath);
});

afterEach(function () {
    File::deleteDirectory($this->tempRoot);
});

function writePluginManifest(string $directory, array $manifest): void
{
    File::ensureDirectoryExists($directory);
    File::put($directory.'/plugin.json', json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}

it('parses and normalizes a valid manifest', function () {
    $manifest = PluginManifest::fromArray([
        'id' => 'reminder',
        'name' => 'یادآور',
        'type' => 'plugin',
        'version' => '1.2.0',
        'scopes' => ['user', 'team', 'record', 'user'],
        'permissions' => ['records.read', 'records.read'],
        'requires' => ['kada' => '>=1.1.0', 'plugins' => ['theme']],
        'conflicts' => ['old-reminder'],
        'provider' => 'Kada\\Plugins\\Reminder\\ReminderServiceProvider',
    ]);

    expect($manifest->id)->toBe('reminder')
        ->and($manifest->type)->toBe(PluginType::Plugin)
        ->and($manifest->scopes)->toHaveCount(3)
        ->and($manifest->permissions)->toBe(['records.read'])
        ->and($manifest->requires)->toBe(['kada' => '>=1.1.0', 'plugins' => ['theme']])
        ->and($manifest->allowsScope(PluginScope::Record))->toBeTrue()
        ->and($manifest->allowsScope(PluginScope::Global))->toBeFalse();
});

it('parses official metadata, permission labels and settings schema from a manifest', function () {
    $manifest = PluginManifest::fromArray([
        'id' => 'structured',
        'name' => 'افزونه ساختارمند',
        'type' => 'plugin',
        'version' => '2.0.0',
        'scopes' => ['team'],
        'permissions' => ['records.read'],
        'description' => 'توضیح افزونه',
        'official' => true,
        'mandatory' => true,
        'permission_labels' => [
            'records.read' => ' خواندن داده ',
            'ignored' => '',
        ],
        'settings' => [
            'default_mode' => ['type' => 'string', 'default' => 'strict'],
        ],
    ]);

    expect($manifest->official)->toBeTrue()
        ->and($manifest->mandatory)->toBeTrue()
        ->and($manifest->description)->toBe('توضیح افزونه')
        ->and($manifest->permissionLabels)->toBe(['records.read' => 'خواندن داده'])
        ->and($manifest->settingsSchema)->toBe([
            'default_mode' => ['type' => 'string', 'default' => 'strict'],
        ])
        ->and($manifest->toArray())->toMatchArray([
            'official' => true,
            'mandatory' => true,
            'permission_labels' => ['records.read' => 'خواندن داده'],
            'settings' => ['default_mode' => ['type' => 'string', 'default' => 'strict']],
        ]);

    expect(fn () => PluginManifest::fromArray([
        'id' => 'badlabels',
        'name' => 'بد',
        'type' => 'plugin',
        'version' => '1.0.0',
        'scopes' => ['team'],
        'permission_labels' => 'records.read',
    ]))->toThrow(InvalidArgumentException::class);
});

it('rejects invalid manifests', function () {
    $base = [
        'id' => 'reminder',
        'name' => 'یادآور',
        'type' => 'plugin',
        'version' => '1.0.0',
        'scopes' => ['team'],
    ];

    expect(fn () => PluginManifest::fromArray([...$base, 'id' => 'Bad ID']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => PluginManifest::fromArray([...$base, 'type' => 'widget']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => PluginManifest::fromArray([...$base, 'scopes' => []]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => PluginManifest::fromArray([...$base, 'scopes' => ['galaxy']]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => PluginManifest::fromArray([...$base, 'permissions' => 'records.read']))->toThrow(InvalidArgumentException::class);
});

it('discovers and syncs modules and plugins without duplicating rows', function () {
    writePluginManifest($this->modulesPath.'/theme', [
        'id' => 'theme',
        'name' => 'پوسته',
        'type' => 'module',
        'version' => '1.0.0',
        'scopes' => ['global', 'user'],
    ]);

    writePluginManifest($this->pluginsPath.'/reminder', [
        'id' => 'reminder',
        'name' => 'یادآور',
        'type' => 'plugin',
        'version' => '1.0.0',
        'scopes' => ['user', 'team', 'record'],
    ]);

    $registry = new PluginRegistry;
    $manifests = $registry->sync($this->modulesPath, $this->pluginsPath);

    expect($manifests)->toHaveCount(2)
        ->and(Plugin::query()->count())->toBe(2)
        ->and(Plugin::query()->where('slug', 'theme')->first()->type)->toBe(PluginType::Module)
        ->and(Plugin::query()->where('slug', 'reminder')->first()->type)->toBe(PluginType::Plugin)
        ->and(Plugin::query()->where('slug', 'reminder')->first()->installed_at)->not->toBeNull();

    writePluginManifest($this->pluginsPath.'/reminder', [
        'id' => 'reminder',
        'name' => 'یادآور',
        'type' => 'plugin',
        'version' => '1.1.0',
        'scopes' => ['user', 'team', 'record'],
    ]);

    $registry->sync($this->modulesPath, $this->pluginsPath);

    expect(Plugin::query()->count())->toBe(2)
        ->and(Plugin::query()->where('slug', 'reminder')->first()->version)->toBe('1.1.0');
});

it('rejects a module placed in the plugins directory', function () {
    writePluginManifest($this->pluginsPath.'/theme', [
        'id' => 'theme',
        'name' => 'پوسته',
        'type' => 'module',
        'version' => '1.0.0',
        'scopes' => ['global'],
    ]);

    expect(fn () => (new PluginRegistry)->discover($this->modulesPath, $this->pluginsPath))
        ->toThrow(InvalidArgumentException::class);
});

it('activates plugins only within declared scopes and supports global activation', function () {
    writePluginManifest($this->pluginsPath.'/reminder', [
        'id' => 'reminder',
        'name' => 'یادآور',
        'type' => 'plugin',
        'version' => '1.0.0',
        'scopes' => ['global', 'user', 'team'],
    ]);

    $registry = new PluginRegistry;
    $registry->sync($this->modulesPath, $this->pluginsPath);

    $activation = $registry->activate('reminder', PluginScope::Team, 5, ['days' => 1]);

    expect($activation->scope_key)->toBe('team:5')
        ->and($activation->enabled)->toBeTrue()
        ->and($registry->isActive('reminder', PluginScope::Team, 5))->toBeTrue()
        ->and($registry->isActive('reminder', PluginScope::Team, 6))->toBeFalse()
        ->and($registry->isActive('reminder', PluginScope::User, 2))->toBeFalse();

    $registry->activate('reminder', PluginScope::Global);

    expect($registry->isActive('reminder', PluginScope::User, 2))->toBeTrue()
        ->and($registry->isActive('reminder', PluginScope::Team, 999))->toBeTrue();

    $registry->deactivate('reminder', PluginScope::Team, 5);

    expect($registry->isActive('reminder', PluginScope::Team, 5))->toBeTrue();

    $registry->deactivate('reminder', PluginScope::Global);

    expect($registry->isActive('reminder', PluginScope::Team, 5))->toBeFalse()
        ->and(PluginActivation::query()->count())->toBe(2);

    expect(fn () => $registry->activate('reminder', PluginScope::Record, 1))
        ->toThrow(InvalidArgumentException::class);

    expect(fn () => $registry->activate('reminder', PluginScope::Team))
        ->toThrow(InvalidArgumentException::class);
});

it('keeps existing tables intact alongside the new plugin tables', function () {
    expect(Plugin::query()->count())->toBe(0)
        ->and(PluginActivation::query()->count())->toBe(0);

    expect(Schema::hasTable('projects'))->toBeTrue()
        ->and(Schema::hasTable('records'))->toBeTrue()
        ->and(Schema::hasTable('record_values'))->toBeTrue()
        ->and(Schema::hasTable('project_record'))->toBeTrue();
});
