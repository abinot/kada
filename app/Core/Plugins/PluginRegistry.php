<?php

namespace App\Core\Plugins;

use App\Enums\PluginScope;
use App\Enums\PluginType;
use App\Models\Plugin;
use App\Models\PluginActivation;
use InvalidArgumentException;

class PluginRegistry
{
    private readonly PluginAutoloader $autoloader;

    public function __construct(?PluginAutoloader $autoloader = null)
    {
        $this->autoloader = $autoloader ?? new PluginAutoloader;
    }

    /**
     * Scan the configured modules and plugins directories for manifests.
     *
     * @return array<string, PluginManifest>
     */
    public function discover(?string $modulesPath = null, ?string $pluginsPath = null): array
    {
        $modulesPath ??= config('kada.modules_path', base_path('modules'));
        $pluginsPath ??= config('kada.plugins_path', base_path('plugins'));

        $manifests = [];

        foreach ([PluginType::Module->value => $modulesPath, PluginType::Plugin->value => $pluginsPath] as $expectedType => $directory) {
            if (! is_dir($directory)) {
                continue;
            }

            foreach (glob(rtrim($directory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'*', GLOB_ONLYDIR) ?: [] as $pluginDirectory) {
                $manifestPath = $pluginDirectory.DIRECTORY_SEPARATOR.'plugin.json';

                if (! is_file($manifestPath)) {
                    continue;
                }

                $manifest = PluginManifest::fromFile($manifestPath);

                if ($manifest->type->value !== $expectedType) {
                    throw new InvalidArgumentException(
                        "Plugin [{$manifest->id}] has type [{$manifest->type->value}] but is located in [{$pluginDirectory}]."
                    );
                }

                if (isset($manifests[$manifest->id])) {
                    throw new InvalidArgumentException("Duplicate plugin id [{$manifest->id}].");
                }

                $manifests[$manifest->id] = $manifest;
            }
        }

        return $manifests;
    }

    /**
     * Discover manifests and persist them in the database.
     *
     * @return array<string, PluginManifest>
     */
    public function sync(?string $modulesPath = null, ?string $pluginsPath = null): array
    {
        $manifests = $this->discover($modulesPath, $pluginsPath);

        foreach ($manifests as $manifest) {
            $plugin = Plugin::query()->firstOrNew(['slug' => $manifest->id]);
            $path = $this->pathFor($manifest, $modulesPath, $pluginsPath);

            $plugin->fill([
                'name' => $manifest->name,
                'type' => $manifest->type,
                'version' => $manifest->version,
                'manifest' => $manifest->toArray(),
                'path' => $path,
            ]);

            if (! $plugin->exists) {
                $plugin->status = 'installed';
                $plugin->installed_at = now();
            }

            $plugin->save();
            $this->autoloader->register($manifest, $path);
        }

        return $manifests;
    }

    public function registerInstalledAutoloaders(): void
    {
        try {
            foreach (Plugin::query()->whereNotNull('path')->get() as $plugin) {
                try {
                    $manifest = PluginManifest::fromArray($plugin->manifest ?? []);
                    $this->autoloader->register($manifest, $plugin->path);
                } catch (InvalidArgumentException) {
                    continue;
                }
            }
        } catch (\Throwable) {
            // Tables may not exist yet before the first migration.
        }
    }

    public function loadPluginRoutes(): void
    {
        $bases = [
            config('kada.modules_path', base_path('modules')),
            config('kada.plugins_path', base_path('plugins')),
        ];

        foreach ($bases as $base) {
            if (! is_dir($base)) {
                continue;
            }

            foreach (glob(rtrim($base, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'*', GLOB_ONLYDIR) ?: [] as $directory) {
                $routes = $directory.DIRECTORY_SEPARATOR.'routes.php';
                $manifest = $directory.DIRECTORY_SEPARATOR.'plugin.json';

                if (is_file($manifest) && is_file($routes)) {
                    try {
                        $parsed = PluginManifest::fromFile($manifest);
                        $this->autoloader->register($parsed, $directory);
                    } catch (InvalidArgumentException) {
                        continue;
                    }

                    require $routes;
                }
            }
        }
    }

    public function activate(
        string $slug,
        PluginScope $scope,
        int|string|null $scopeId = null,
        array $settings = [],
        array $permissions = [],
    ): PluginActivation {
        $plugin = $this->findOrFail($slug);
        $manifest = PluginManifest::fromArray($plugin->manifest);

        if (! $manifest->allowsScope($scope)) {
            throw new InvalidArgumentException("Plugin [{$slug}] does not support scope [{$scope->value}].");
        }

        foreach ($permissions as $permission) {
            if (! is_string($permission) || ! in_array($permission, $manifest->permissions, true)) {
                $name = is_string($permission) ? $permission : get_debug_type($permission);

                throw new InvalidArgumentException("Plugin [{$slug}] did not request permission [{$name}].");
            }
        }

        $normalizedScopeId = $this->normalizeScopeId($scope, $scopeId);
        $scopeKey = $scope->scopeKey($normalizedScopeId);

        $activation = PluginActivation::query()->firstOrNew([
            'plugin_id' => $plugin->id,
            'scope_key' => $scopeKey,
        ]);

        $activation->fill([
            'scope_type' => $scope,
            'scope_id' => $normalizedScopeId,
            'enabled' => true,
            'settings' => $settings === [] ? null : $settings,
            'permissions' => $permissions === [] ? null : array_values(array_unique($permissions)),
        ]);

        $activation->save();

        return $activation;
    }

    public function resolveActiveActivation(
        string $slug,
        PluginScope $scope,
        int|string|null $scopeId = null,
    ): ?PluginActivation {
        $plugin = Plugin::query()->where('slug', $slug)->first();

        if (! $plugin) {
            return null;
        }

        $normalizedScopeId = $this->normalizeScopeId($scope, $scopeId);

        $activation = PluginActivation::query()
            ->where('plugin_id', $plugin->id)
            ->where('scope_key', $scope->scopeKey($normalizedScopeId))
            ->where('enabled', true)
            ->first();

        if ($activation || $scope === PluginScope::Global) {
            return $activation;
        }

        return PluginActivation::query()
            ->where('plugin_id', $plugin->id)
            ->where('scope_key', PluginScope::Global->scopeKey())
            ->where('enabled', true)
            ->first();
    }

    public function deactivate(string $slug, PluginScope $scope, int|string|null $scopeId = null): void
    {
        $plugin = $this->findOrFail($slug);

        if ($plugin->isModule()) {
            throw new InvalidArgumentException("Module [{$slug}] is mandatory and cannot be deactivated.");
        }

        $normalizedScopeId = $this->normalizeScopeId($scope, $scopeId);

        PluginActivation::query()
            ->where('plugin_id', $plugin->id)
            ->where('scope_key', $scope->scopeKey($normalizedScopeId))
            ->update(['enabled' => false]);
    }

    public function isActive(string $slug, PluginScope $scope, int|string|null $scopeId = null): bool
    {
        return $this->resolveActiveActivation($slug, $scope, $scopeId) !== null;
    }

    public function findOrFail(string $slug): Plugin
    {
        $plugin = Plugin::query()->where('slug', $slug)->first();

        if (! $plugin) {
            throw new InvalidArgumentException("Plugin [{$slug}] is not installed.");
        }

        return $plugin;
    }

    private function normalizeScopeId(PluginScope $scope, int|string|null $scopeId): ?int
    {
        if (! $scope->requiresId()) {
            return null;
        }

        if ($scopeId === null || $scopeId === '') {
            throw new InvalidArgumentException("Scope [{$scope->value}] requires an id.");
        }

        return (int) $scopeId;
    }

    private function pathFor(PluginManifest $manifest, ?string $modulesPath, ?string $pluginsPath): string
    {
        $base = $manifest->type === PluginType::Module
            ? ($modulesPath ?? config('kada.modules_path', base_path('modules')))
            : ($pluginsPath ?? config('kada.plugins_path', base_path('plugins')));

        return rtrim($base, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$manifest->id;
    }
}
