<?php

use App\Core\Plugins\PluginManager;
use App\Enums\PluginScope;
use App\Models\Plugin;
use Illuminate\Support\Facades\File;

it('discovers the optional reminder plugin and respects its manifest rules', function () {
    $manager = app(PluginManager::class);
    $manager->sync();

    $plugin = Plugin::query()->where('slug', 'reminder')->sole();

    expect($plugin->name)->toBe('یادآور')
        ->and($plugin->type->value)->toBe('plugin')
        ->and($plugin->path)->toBe(base_path('plugins/reminder'))
        ->and($plugin->manifest['requires']['plugins'])->toBe(['theme'])
        ->and(class_exists('Plugins\\Reminder\\Main'))->toBeTrue();

    $manager->activate('reminder', PluginScope::Record, 42, [], ['records.read']);

    expect($manager->isEnabledFor('reminder', PluginScope::Record, 42))->toBeTrue()
        ->and($manager->allows('reminder', 'records.read', PluginScope::Record, 42))->toBeTrue()
        ->and($manager->allows('reminder', 'reminders.write', PluginScope::Record, 42))->toBeFalse()
        ->and(fn () => $manager->activate('reminder', PluginScope::Template, 1))
        ->toThrow(InvalidArgumentException::class);

    $manager->deactivate('reminder', PluginScope::Record, 42);

    expect($manager->isEnabledFor('reminder', PluginScope::Record, 42))->toBeFalse();
});

it('autoloads plugin classes from discovered directories without composer', function () {
    $root = sys_get_temp_dir().'/kada-autoload-'.uniqid();
    $pluginsPath = $root.'/plugins';
    $suffix = 'Zip'.bin2hex(random_bytes(4));
    $slug = strtolower($suffix);
    $namespace = 'Plugins\\'.$suffix;
    $fqcn = $namespace.'\\Main';
    $directory = $pluginsPath.'/'.$slug;

    File::ensureDirectoryExists($directory);
    File::put($directory.'/plugin.json', json_encode([
        'id' => $slug,
        'name' => 'آزمایشی',
        'type' => 'plugin',
        'version' => '1.0.0',
        'scopes' => ['global'],
        'provider' => $fqcn,
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    File::put($directory.'/Main.php', "<?php\n\nnamespace {$namespace};\n\nfinal class Main {}\n");

    config([
        'kada.modules_path' => $root.'/modules',
        'kada.plugins_path' => $pluginsPath,
    ]);

    try {
        app(PluginManager::class)->sync();

        expect(class_exists($fqcn))->toBeTrue()
            ->and((new ReflectionClass($fqcn))->getFileName())->toBe($directory.'/Main.php');
    } finally {
        File::deleteDirectory($root);
    }
});
