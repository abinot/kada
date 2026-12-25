<?php

use App\Core\Plugins\PluginManager;
use App\Enums\PluginScope;
use App\Models\Plugin;
use App\Models\PluginActivation;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->tempRoot = sys_get_temp_dir().'/kada-plugin-manage-'.uniqid();
    $this->modulesPath = $this->tempRoot.'/modules';
    $this->pluginsPath = $this->tempRoot.'/plugins';
    File::ensureDirectoryExists($this->modulesPath);
    File::ensureDirectoryExists($this->pluginsPath);

    config([
        'kada.modules_path' => $this->modulesPath,
        'kada.plugins_path' => $this->pluginsPath,
    ]);
});

afterEach(function () {
    File::deleteDirectory($this->tempRoot);
});

function writeManagementManifest(string $directory, array $manifest): void
{
    File::ensureDirectoryExists($directory);
    File::put($directory.'/plugin.json', json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}

it('enforces manifest permissions and resolves the most specific activation', function () {
    writeManagementManifest($this->pluginsPath.'/reminder', [
        'id' => 'reminder',
        'name' => 'یادآور',
        'type' => 'plugin',
        'version' => '1.0.0',
        'scopes' => ['global', 'team'],
        'permissions' => ['records.read', 'records.write'],
    ]);

    $manager = app(PluginManager::class);
    $manager->sync();

    $manager->activate('reminder', PluginScope::Team, 5, [], ['records.read']);

    expect($manager->allows('reminder', 'records.read', PluginScope::Team, 5))->toBeTrue()
        ->and($manager->allows('reminder', 'records.write', PluginScope::Team, 5))->toBeFalse();

    expect(fn () => $manager->activate('reminder', PluginScope::Team, 6, [], ['records.delete']))
        ->toThrow(InvalidArgumentException::class);

    $manager->activate('reminder', PluginScope::Global, null, [], ['records.write']);

    expect($manager->allows('reminder', 'records.write', PluginScope::Team, 6))->toBeTrue()
        ->and($manager->allows('reminder', 'records.write', PluginScope::Team, 5))->toBeFalse()
        ->and($manager->allows('reminder', 'records.read', PluginScope::Team, 5))->toBeTrue()
        ->and($manager->allows('reminder', 'records.read', PluginScope::Team, 999))->toBeFalse()
        ->and(PluginActivation::query()->count())->toBe(2);
});

it('checks required and conflicting plugins before activation', function () {
    writeManagementManifest($this->pluginsPath.'/reminder', [
        'id' => 'reminder',
        'name' => 'یادآور',
        'type' => 'plugin',
        'version' => '1.0.0',
        'scopes' => ['team'],
        'requires' => ['plugins' => ['theme']],
    ]);

    $manager = app(PluginManager::class);
    $manager->sync();

    expect(fn () => $manager->activate('reminder', PluginScope::Team, 1))
        ->toThrow(InvalidArgumentException::class);

    writeManagementManifest($this->modulesPath.'/theme', [
        'id' => 'theme',
        'name' => 'پوسته',
        'type' => 'module',
        'version' => '1.0.0',
        'scopes' => ['global'],
    ]);
    $manager->sync();

    expect($manager->activate('reminder', PluginScope::Team, 1)->enabled)->toBeTrue();

    writeManagementManifest($this->pluginsPath.'/legacy', [
        'id' => 'legacy',
        'name' => 'قدیمی',
        'type' => 'plugin',
        'version' => '1.0.0',
        'scopes' => ['team'],
        'conflicts' => ['reminder'],
    ]);

    expect(fn () => $manager->sync())->not->toThrow(InvalidArgumentException::class)
        ->and(Plugin::query()->where('slug', 'legacy')->exists())->toBeTrue()
        ->and(fn () => $manager->activate('legacy', PluginScope::Team, 1))
        ->toThrow(InvalidArgumentException::class);
});

it('manages plugins through artisan commands', function () {
    writeManagementManifest($this->pluginsPath.'/reminder', [
        'id' => 'reminder',
        'name' => 'یادآور',
        'type' => 'plugin',
        'version' => '1.0.0',
        'scopes' => ['global', 'team'],
        'permissions' => ['records.read'],
    ]);

    $this->artisan('kada:plugins:scan')->assertSuccessful();
    $this->artisan('kada:plugins:list')->expectsOutputToContain('reminder')->assertSuccessful();

    $this->artisan('kada:plugins:activate', [
        'slug' => 'reminder',
        'scope' => 'team',
        'scopeId' => 5,
        '--permission' => ['records.read'],
    ])->assertSuccessful();

    $activation = PluginActivation::query()->sole();

    expect($activation->scope_key)->toBe('team:5')
        ->and($activation->permissions)->toBe(['records.read'])
        ->and($activation->enabled)->toBeTrue();

    $this->artisan('kada:plugins:deactivate', [
        'slug' => 'reminder',
        'scope' => 'team',
        'scopeId' => 5,
    ])->assertSuccessful();

    expect($activation->fresh()->enabled)->toBeFalse();

    $this->artisan('kada:plugins:activate', [
        'slug' => 'reminder',
        'scope' => 'galaxy',
    ])->assertFailed();
});
