<?php

namespace App\Core\Plugins;

use App\Enums\PluginScope;
use App\Enums\PluginType;
use App\Models\Plugin;
use App\Models\PluginActivation;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class PluginRegistry
{
    private const BUNDLED = ['framework', 'reminder', 'automation', 'reports', 'connector', 'notifications'];

    /** @var array<string, string> */
    private array $installed = [];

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

                if (! is_file($manifestPath) || is_link($pluginDirectory) || is_link($manifestPath)) {
                    continue;
                }

                $manifest = PluginManifest::fromFile($manifestPath);

                if ($manifest->id !== basename($pluginDirectory)) {
                    throw new InvalidArgumentException('نام پوشه باید با شناسهٔ افزونه یکسان باشد.');
                }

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
            $this->persist($manifest, $this->pathFor($manifest, $modulesPath, $pluginsPath));
        }

        return $manifests;
    }

    /**
     * Bootstrap shipped extensions without silently upgrading installed versions.
     *
     * @return array<string, PluginManifest>
     */
    public function setup(): array
    {
        $manifests = $this->discover();
        $installed = Plugin::query()->pluck('slug')->all();
        foreach ($manifests as $manifest) {
            if (! in_array($manifest->id, $installed, true)
                && ($manifest->type === PluginType::Module || in_array($manifest->id, self::BUNDLED, true))) {
                $this->persist($manifest, $this->pathFor($manifest, null, null));
            }
        }

        return $manifests;
    }

    public function installLocal(string $slug, bool $upgrade = false): Plugin
    {
        $manifest = $this->discover()[$slug] ?? throw new InvalidArgumentException('بستهٔ محلی معتبر پیدا نشد.');
        if (! $upgrade && $manifest->type === PluginType::Module) {
            throw new InvalidArgumentException('نصب دستی ماژول مجاز نیست.');
        }

        return $this->persist($manifest, $this->pathFor($manifest, null, null), $upgrade);
    }

    private function persist(PluginManifest $manifest, string $path, ?bool $upgrade = null): Plugin
    {
        $plugin = DB::transaction(function () use ($manifest, $path, $upgrade): Plugin {
            $plugin = Plugin::query()->lockForUpdate()->firstOrNew(['slug' => $manifest->id]);
            if ($upgrade !== null && $plugin->exists !== $upgrade) {
                throw new InvalidArgumentException('وضعیت نصب تغییر کرده است. فهرست را تازه کنید.');
            }
            if ($plugin->exists) {
                $comparison = version_compare($manifest->version, $plugin->version);
                if ($manifest->type !== $plugin->type || $comparison < 0 || ($upgrade && $comparison === 0)) {
                    throw new InvalidArgumentException('نوع افزونه یا نسخهٔ به‌روزرسانی معتبر نیست.');
                }

                if ($comparison > 0) {
                    app(PluginUpgrade::class)->apply($plugin, $manifest);
                }
            }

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

            return $plugin;
        });
        $this->autoloader->register($manifest, $path);

        return $plugin;
    }

    public function registerInstalledAutoloaders(): void
    {
        try {
            foreach (Plugin::query()->whereNotNull('path')->get() as $plugin) {
                try {
                    $manifest = PluginManifest::fromArray($plugin->manifest ?? []);
                    $path = $this->pathFor($manifest, null, null);
                    if ($manifest->id !== $plugin->slug || $manifest->type !== $plugin->type
                        || $plugin->path !== $path || is_link($path) || ! is_dir($path)) {
                        continue;
                    }
                    $this->installed[$path] = $plugin->version;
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

        foreach ($bases as $index => $base) {
            if (! is_dir($base)) {
                continue;
            }

            foreach (glob(rtrim($base, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'*', GLOB_ONLYDIR) ?: [] as $directory) {
                $routes = $directory.DIRECTORY_SEPARATOR.'routes.php';
                $manifest = $directory.DIRECTORY_SEPARATOR.'plugin.json';

                if (is_file($manifest) && is_file($routes) && ! is_link($directory) && ! is_link($manifest) && ! is_link($routes)) {
                    try {
                        $parsed = PluginManifest::fromFile($manifest);
                        if (basename($directory) !== $parsed->id || ($index === 0) !== ($parsed->type === PluginType::Module)) {
                            continue;
                        }
                        if ($index === 1 && ! in_array($parsed->id, self::BUNDLED, true)
                            && ($this->installed[$directory] ?? null) !== $parsed->version) {
                            continue;
                        }
                        $this->autoloader->register($parsed, $directory);
                    } catch (InvalidArgumentException) {
                        continue;
                    }

                    require $routes;
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  array<int, string>  $permissions
     */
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

        foreach ($permissions as $index => $permission) {
            if (! in_array($permission, $manifest->permissions, true)) {
                throw new InvalidArgumentException("Plugin [{$slug}] did not request the permission at index [{$index}].");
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
            'permissions' => $permissions === [] ? null : array_values(array_unique($permissions)),
        ]);
        $settings = app(PluginSettings::class)->validate($manifest, $activation, $settings);
        $activation->settings = $settings ?: null;
        $activation->save();

        return $activation;
    }

    public function resolveActiveActivation(
        string $slug,
        PluginScope $scope,
        int|string|null $scopeId = null,
    ): ?PluginActivation {
        $key = $scope->scopeKey($this->normalizeScopeId($scope, $scopeId));

        return PluginActivation::query()
            ->whereHas('plugin', fn ($query) => $query->where('slug', $slug))
            ->whereIn('scope_key', [$key, PluginScope::Global->scopeKey()])
            ->where('enabled', true)
            ->orderByRaw('CASE WHEN scope_key = ? THEN 0 ELSE 1 END', [$key])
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

        if (filter_var($scopeId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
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
