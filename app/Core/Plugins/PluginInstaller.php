<?php

namespace App\Core\Plugins;

use App\Enums\PluginType;
use App\Models\Plugin;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use ZipArchive;

class PluginInstaller
{
    private const MAX_FILES = 1000;

    private const MAX_UNCOMPRESSED_BYTES = 20 * 1024 * 1024;

    public function __construct(private readonly PluginManager $manager) {}

    public function install(string $zipPath): Plugin
    {
        if (! is_file($zipPath)) {
            throw new InvalidArgumentException('Plugin archive was not found.');
        }

        $pluginsPath = rtrim((string) config('kada.plugins_path', base_path('plugins')), DIRECTORY_SEPARATOR);
        File::ensureDirectoryExists($pluginsPath);

        $zip = new ZipArchive;

        if ($zip->open($zipPath) !== true) {
            throw new InvalidArgumentException('The plugin package is not a valid ZIP archive.');
        }

        $staging = null;
        $installedDirectory = null;

        try {
            $files = $this->collectSafeFiles($zip);
            $rootPrefix = $this->detectRootPrefix($files);
            $manifestJson = $zip->getFromName($rootPrefix.'plugin.json');

            if ($manifestJson === false) {
                throw new InvalidArgumentException('The ZIP package must contain plugin.json.');
            }

            $manifestData = json_decode($manifestJson, true);

            if (! is_array($manifestData)) {
                throw new InvalidArgumentException('The plugin manifest is not valid JSON.');
            }

            $manifest = PluginManifest::fromArray($manifestData);

            if ($manifest->type !== PluginType::Plugin) {
                throw new InvalidArgumentException('Only optional plugins can be installed from a ZIP package.');
            }

            $targetDirectory = $pluginsPath.DIRECTORY_SEPARATOR.$manifest->id;

            if (Plugin::query()->where('slug', $manifest->id)->exists() || is_dir($targetDirectory)) {
                throw new InvalidArgumentException("Plugin [{$manifest->id}] is already installed.");
            }

            $staging = $pluginsPath.DIRECTORY_SEPARATOR.'.install-'.bin2hex(random_bytes(8));
            File::ensureDirectoryExists($staging);

            foreach (array_keys($files) as $entry) {
                if (! str_starts_with($entry, $rootPrefix)) {
                    continue;
                }

                $relative = substr($entry, strlen($rootPrefix));

                if ($relative === false || $relative === '') {
                    continue;
                }

                $target = $staging.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
                File::ensureDirectoryExists(dirname($target));

                $stream = $zip->getStream($entry);
                $destination = fopen($target, 'wb');

                if (! is_resource($stream) || $destination === false) {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }

                    throw new InvalidArgumentException("Could not extract ZIP entry [{$entry}].");
                }

                stream_copy_to_stream($stream, $destination);
                fclose($stream);
                fclose($destination);
            }

            if (! is_file($staging.DIRECTORY_SEPARATOR.'plugin.json')) {
                throw new InvalidArgumentException('The plugin manifest was not extracted from the ZIP package.');
            }

            if (! rename($staging, $targetDirectory)) {
                throw new RuntimeException("Could not move plugin [{$manifest->id}] into the plugins directory.");
            }

            $staging = null;
            $installedDirectory = $targetDirectory;

            $this->manager->sync();
            $plugin = Plugin::query()->where('slug', $manifest->id)->first();

            if (! $plugin) {
                throw new RuntimeException("Plugin [{$manifest->id}] was not registered after installation.");
            }

            return $plugin;
        } catch (Throwable $exception) {
            if ($staging !== null && is_dir($staging)) {
                File::deleteDirectory($staging);
            }

            if ($installedDirectory !== null && is_dir($installedDirectory)) {
                File::deleteDirectory($installedDirectory);
            }

            throw $exception;
        } finally {
            $zip->close();
        }
    }

    /**
     * @return array<string, int>
     */
    private function collectSafeFiles(ZipArchive $zip): array
    {
        $files = [];
        $totalBytes = 0;

        if ($zip->numFiles > self::MAX_FILES) {
            throw new InvalidArgumentException('The plugin package contains too many files.');
        }

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = $zip->getNameIndex($index);

            if ($name === false || $name === '') {
                continue;
            }

            $this->assertSafeEntry($name, $zip, $index);

            if (str_ends_with($name, '/') || str_starts_with($name, '__MACOSX/') || basename($name) === '.DS_Store') {
                continue;
            }

            $stat = $zip->statIndex($index);
            $size = is_array($stat) ? (int) ($stat['size'] ?? 0) : 0;
            $totalBytes += $size;

            if ($totalBytes > self::MAX_UNCOMPRESSED_BYTES) {
                throw new InvalidArgumentException('The plugin package is too large when extracted.');
            }

            $files[$name] = $size;
        }

        if ($files === []) {
            throw new InvalidArgumentException('The plugin package is empty.');
        }

        return $files;
    }

    private function assertSafeEntry(string $name, ZipArchive $zip, int $index): void
    {
        if (str_contains($name, "\0")
            || str_contains($name, '\\')
            || str_starts_with($name, '/')
            || preg_match('/^[A-Za-z]:/', $name) === 1) {
            throw new InvalidArgumentException("Unsafe path in plugin package: [{$name}].");
        }

        $segments = explode('/', $name);

        foreach ($segments as $position => $segment) {
            if ($segment === '..' || $segment === '.') {
                throw new InvalidArgumentException("Unsafe path in plugin package: [{$name}].");
            }

            if ($segment === '' && $position !== count($segments) - 1) {
                throw new InvalidArgumentException("Unsafe path in plugin package: [{$name}].");
            }
        }

        $operationsSystem = 0;
        $attributes = 0;

        if ($zip->getExternalAttributesIndex($index, $operationsSystem, $attributes)) {
            $unixSystem = defined('ZipArchive::OPSYS_UNIX') ? ZipArchive::OPSYS_UNIX : 3;
            $fileType = ($attributes >> 16) & 0170000;

            if ($operationsSystem === $unixSystem && $fileType === 0120000) {
                throw new InvalidArgumentException("Symbolic links are not allowed in plugin packages: [{$name}].");
            }
        }
    }

    /**
     * @param  array<string, int>  $files
     */
    private function detectRootPrefix(array $files): string
    {
        if (isset($files['plugin.json'])) {
            return '';
        }

        $topDirectories = [];

        foreach (array_keys($files) as $name) {
            if (! str_contains($name, '/')) {
                throw new InvalidArgumentException('The ZIP package must contain plugin.json at its root or inside one folder.');
            }

            $topDirectories[explode('/', $name)[0]] = true;
        }

        if (count($topDirectories) === 1) {
            $directory = array_key_first($topDirectories);

            if (isset($files[$directory.'/plugin.json'])) {
                return $directory.'/';
            }
        }

        throw new InvalidArgumentException('The ZIP package must contain plugin.json at its root or inside one folder.');
    }
}
