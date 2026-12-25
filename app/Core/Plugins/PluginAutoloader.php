<?php

namespace App\Core\Plugins;

class PluginAutoloader
{
    /**
     * @var array<string, array<int, string>>
     */
    private array $pathsByPrefix = [];

    private bool $registered = false;

    public function register(PluginManifest $manifest, ?string $path): void
    {
        if (! $manifest->provider || ! is_string($path) || ! is_dir($path)) {
            return;
        }

        $provider = ltrim($manifest->provider, '\\');
        $separator = strrpos($provider, '\\');

        if ($separator === false) {
            return;
        }

        $prefix = substr($provider, 0, $separator);
        $normalizedPath = rtrim($path, DIRECTORY_SEPARATOR);

        if (! in_array($normalizedPath, $this->pathsByPrefix[$prefix] ?? [], true)) {
            $this->pathsByPrefix[$prefix][] = $normalizedPath;
        }

        $this->registerLoader();
    }

    private function registerLoader(): void
    {
        if ($this->registered) {
            return;
        }

        $this->registered = true;

        spl_autoload_register(function (string $class): void {
            foreach ($this->pathsByPrefix as $prefix => $paths) {
                $prefixWithSeparator = $prefix.'\\';

                if (! str_starts_with($class, $prefixWithSeparator)) {
                    continue;
                }

                $relative = str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefixWithSeparator)));

                foreach ($paths as $path) {
                    $file = $path.DIRECTORY_SEPARATOR.$relative.'.php';

                    if (is_file($file)) {
                        require_once $file;

                        return;
                    }
                }
            }
        });
    }
}
