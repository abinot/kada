<?php

namespace App\Core\Plugins;

use App\Enums\PluginScope;
use App\Models\Plugin;
use App\Models\PluginActivation;
use InvalidArgumentException;

class PluginManager
{
    public function __construct(private readonly PluginRegistry $registry) {}

    /**
     * @return array<string, PluginManifest>
     */
    public function sync(?string $modulesPath = null, ?string $pluginsPath = null): array
    {
        return $this->registry->sync($modulesPath, $pluginsPath);
    }

    /** @return array<string, PluginManifest> */
    public function setup(): array
    {
        return $this->registry->setup();
    }

    public function installLocal(string $slug, bool $upgrade = false): Plugin
    {
        return $this->registry->installLocal($slug, $upgrade);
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
        $plugin = $this->registry->findOrFail($slug);
        $manifest = PluginManifest::fromArray($plugin->manifest);
        $installed = Plugin::query()->pluck('slug')->all();

        $this->assertCompatible($manifest, $installed, []);

        return $this->registry->activate($slug, $scope, $scopeId, $settings, $permissions);
    }

    public function deactivate(string $slug, PluginScope $scope, int|string|null $scopeId = null): void
    {
        $this->registry->deactivate($slug, $scope, $scopeId);
    }

    public function isEnabledFor(string $slug, PluginScope $scope, int|string|null $scopeId = null): bool
    {
        return $this->registry->isActive($slug, $scope, $scopeId);
    }

    public function activationFor(string $slug, PluginScope $scope, int|string|null $scopeId = null): ?PluginActivation
    {
        return $this->registry->resolveActiveActivation($slug, $scope, $scopeId);
    }

    public function allows(string $slug, string $permission, PluginScope $scope, int|string|null $scopeId = null): bool
    {
        $activation = $this->activationFor($slug, $scope, $scopeId);

        if (! $activation) {
            return false;
        }

        return in_array($permission, $activation->permissions ?? [], true);
    }

    /**
     * @param  array<int, string>  $installed
     * @param  array<string, PluginManifest>  $pending
     */
    private function assertCompatible(PluginManifest $manifest, array $installed, array $pending): void
    {
        $available = array_values(array_unique([...$installed, ...array_keys($pending)]));
        $required = $manifest->requires['plugins'] ?? [];

        foreach ($required as $requiredSlug) {
            if (! in_array($requiredSlug, $available, true)) {
                throw new InvalidArgumentException(
                    "Plugin [{$manifest->id}] requires plugin [{$requiredSlug}] which is not installed."
                );
            }
        }

        foreach ($manifest->conflicts as $conflictSlug) {
            if (in_array($conflictSlug, $available, true)) {
                throw new InvalidArgumentException(
                    "Plugin [{$manifest->id}] conflicts with installed plugin [{$conflictSlug}]."
                );
            }
        }
    }
}
