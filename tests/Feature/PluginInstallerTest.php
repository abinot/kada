<?php

use App\Core\Plugins\PluginInstaller;
use App\Models\Plugin;
use App\Models\PluginActivation;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->tempRoot = sys_get_temp_dir().'/kada-installer-'.uniqid();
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

function createInstallerZip(string $zipPath, array $files): void
{
    $zip = new ZipArchive;
    $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);

    foreach ($files as $name => $content) {
        $zip->addFromString($name, $content);
    }

    $zip->close();
}

it('installs a plugin from a zip package without activating it', function () {
    $zipPath = $this->tempRoot.'/zipdemo.zip';

    createInstallerZip($zipPath, [
        'package/plugin.json' => json_encode([
            'id' => 'zipdemo',
            'name' => 'افزونه آزمایشی',
            'type' => 'plugin',
            'version' => '1.0.0',
            'scopes' => ['global', 'team'],
            'provider' => 'Plugins\\Zipdemo\\Main',
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        'package/Main.php' => "<?php\n\nnamespace Plugins\\Zipdemo;\n\nfinal class Main {}\n",
        'package/Services/Helper.php' => "<?php\n\nnamespace Plugins\\Zipdemo\\Services;\n\nfinal class Helper {}\n",
    ]);

    $this->artisan('kada:plugins:install', ['file' => $zipPath])
        ->expectsOutputToContain('zipdemo')
        ->assertSuccessful();

    $plugin = Plugin::query()->where('slug', 'zipdemo')->sole();

    expect($plugin->version)->toBe('1.0.0')
        ->and($plugin->type->value)->toBe('plugin')
        ->and($plugin->path)->toBe($this->pluginsPath.'/zipdemo')
        ->and(is_file($this->pluginsPath.'/zipdemo/Main.php'))->toBeTrue()
        ->and(is_file($this->pluginsPath.'/zipdemo/Services/Helper.php'))->toBeTrue()
        ->and(class_exists('Plugins\\Zipdemo\\Main'))->toBeTrue()
        ->and(PluginActivation::query()->count())->toBe(0);
});

it('rejects zip packages with unsafe paths', function () {
    $zipPath = $this->tempRoot.'/unsafe.zip';

    createInstallerZip($zipPath, [
        'plugin.json' => json_encode([
            'id' => 'unsafe',
            'name' => 'ناامن',
            'type' => 'plugin',
            'version' => '1.0.0',
            'scopes' => ['global'],
        ], JSON_THROW_ON_ERROR),
        '../evil.php' => '<?php echo "bad";',
    ]);

    expect(fn () => app(PluginInstaller::class)->install($zipPath))
        ->toThrow(InvalidArgumentException::class, 'Unsafe path');

    expect(file_exists($this->tempRoot.'/evil.php'))->toBeFalse()
        ->and(file_exists($this->pluginsPath.'/unsafe'))->toBeFalse()
        ->and(Plugin::query()->where('slug', 'unsafe')->exists())->toBeFalse();
});

it('rejects modules and duplicate plugin installations', function () {
    $moduleZip = $this->tempRoot.'/module.zip';

    createInstallerZip($moduleZip, [
        'plugin.json' => json_encode([
            'id' => 'notoptional',
            'name' => 'ماژول',
            'type' => 'module',
            'version' => '1.0.0',
            'scopes' => ['global'],
        ], JSON_THROW_ON_ERROR),
    ]);

    expect(fn () => app(PluginInstaller::class)->install($moduleZip))
        ->toThrow(InvalidArgumentException::class, 'Only optional plugins');

    $pluginZip = $this->tempRoot.'/dupe.zip';
    $manifest = [
        'id' => 'dupe',
        'name' => 'تکراری',
        'type' => 'plugin',
        'version' => '1.0.0',
        'scopes' => ['global'],
    ];

    createInstallerZip($pluginZip, [
        'plugin.json' => json_encode($manifest, JSON_THROW_ON_ERROR),
        'Main.php' => "<?php\n\nnamespace Plugins\\Dupe;\n\nfinal class Main {}\n",
    ]);

    $installer = app(PluginInstaller::class);
    $installer->install($pluginZip);

    expect(fn () => $installer->install($pluginZip))
        ->toThrow(InvalidArgumentException::class, 'already installed');
});
