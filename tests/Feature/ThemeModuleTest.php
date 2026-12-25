<?php

use App\Core\Plugins\PluginManager;
use App\Enums\PluginScope;
use App\Models\Plugin;

it('discovers the real mandatory theme module from the modules directory', function () {
    $manifests = app(PluginManager::class)->sync();
    $plugin = Plugin::query()->where('slug', 'theme')->sole();

    expect($manifests)->toHaveKey('theme')
        ->and($plugin->name)->toBe('پوسته')
        ->and($plugin->type->value)->toBe('module')
        ->and($plugin->version)->toBe('1.0.0')
        ->and($plugin->path)->toBe(base_path('modules/theme'))
        ->and($plugin->manifest['provider'])->toBe('Modules\\Theme\\Main')
        ->and(class_exists('Modules\\Theme\\Main'))->toBeTrue();
});

it('prevents deactivating or deleting mandatory modules', function () {
    $manager = app(PluginManager::class);
    $manager->sync();
    $manager->activate('theme', PluginScope::Global);

    expect(fn () => $manager->deactivate('theme', PluginScope::Global))
        ->toThrow(InvalidArgumentException::class, 'mandatory');

    $this->artisan('kada:plugins:deactivate', [
        'slug' => 'theme',
        'scope' => 'global',
    ])->assertFailed();

    $plugin = Plugin::query()->where('slug', 'theme')->sole();

    expect(fn () => $plugin->delete())
        ->toThrow(InvalidArgumentException::class, 'mandatory')
        ->and($manager->isEnabledFor('theme', PluginScope::Global))->toBeTrue()
        ->and(Plugin::query()->where('slug', 'theme')->exists())->toBeTrue();
});
