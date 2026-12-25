<?php

namespace App\Core\Plugins;

use App\Enums\PluginScope;
use App\Enums\PluginType;
use InvalidArgumentException;

final class PluginManifest
{
    /**
     * @param  array<int, PluginScope>  $scopes
     * @param  array<int, string>  $permissions
     * @param  array<int, string>  $conflicts
     * @param  array{kada?: string, plugins?: array<int, string>}  $requires
     * @param  array<string, string>  $permissionLabels
     * @param  array<string, mixed>  $settingsSchema
     * @param  array<string, array{settings?: array<string, string>, record_values?: array<string, string>}>  $upgrades
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly PluginType $type,
        public readonly string $version,
        public readonly array $scopes,
        public readonly array $permissions = [],
        public readonly array $requires = [],
        public readonly array $conflicts = [],
        public readonly ?string $provider = null,
        public readonly ?string $description = null,
        public readonly bool $official = false,
        public readonly bool $mandatory = false,
        public readonly array $permissionLabels = [],
        public readonly array $settingsSchema = [],
        public readonly array $upgrades = [],
        public readonly bool $legacySettings = false,
    ) {}

    public static function fromFile(string $path): self
    {
        if (! is_file($path)) {
            throw new InvalidArgumentException("Plugin manifest not found at [{$path}].");
        }

        $raw = file_get_contents($path);
        $data = json_decode($raw === false ? '' : $raw, true);

        if (! is_array($data)) {
            throw new InvalidArgumentException("Plugin manifest at [{$path}] is not valid JSON.");
        }

        return self::fromArray($data);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $id = $data['id'] ?? null;

        if (! is_string($id) || ! preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/D', $id)) {
            throw new InvalidArgumentException('Plugin manifest [id] must be a lowercase slug.');
        }

        $name = $data['name'] ?? null;

        if (! is_string($name) || trim($name) === '') {
            throw new InvalidArgumentException("Plugin [{$id}] must have a name.");
        }

        $type = PluginType::tryFrom((string) ($data['type'] ?? ''));

        if ($type === null) {
            throw new InvalidArgumentException("Plugin [{$id}] has an invalid type.");
        }

        $version = $data['version'] ?? null;

        if (! is_string($version) || strlen($version) > 32 || ! preg_match('/^\d+(?:\.\d+)*(?:[-+][a-z0-9.-]+)?$/iD', $version)) {
            throw new InvalidArgumentException("Plugin [{$id}] must have a version.");
        }

        $scopes = self::parseScopes($id, $data['scopes'] ?? null);
        $permissions = self::parseStringList($id, 'permissions', $data['permissions'] ?? []);
        $conflicts = self::parseStringList($id, 'conflicts', $data['conflicts'] ?? []);
        $requires = $data['requires'] ?? [];

        if (! is_array($requires)) {
            throw new InvalidArgumentException("Plugin [{$id}] field [requires] must be an object.");
        }

        $requiresPlugins = self::parseStringList($id, 'requires.plugins', $requires['plugins'] ?? []);
        $requiresKada = $requires['kada'] ?? null;

        if ($requiresKada !== null && ! is_string($requiresKada)) {
            throw new InvalidArgumentException("Plugin [{$id}] field [requires.kada] must be a string.");
        }

        $provider = $data['provider'] ?? null;
        $description = $data['description'] ?? null;
        $permissionLabels = $data['permission_labels'] ?? [];
        $settingsSchema = $data['settings'] ?? [];

        if (! is_array($settingsSchema) || ! is_array($data['upgrades'] ?? [])) {
            throw new InvalidArgumentException("Plugin [{$id}] has invalid settings or upgrades.");
        }

        PluginSettings::assertSchema($settingsSchema);
        foreach ($data['upgrades'] ?? [] as $to => $step) {
            if (! preg_match('/^\d+(?:\.\d+)*$/D', (string) $to) || ! is_array($step)
                || array_diff(array_keys($step), ['settings', 'record_values']) !== []) {
                throw new InvalidArgumentException('مرحلهٔ به‌روزرسانی نامعتبر است.');
            }
            foreach ($step as $renames) {
                if (! is_array($renames)) {
                    throw new InvalidArgumentException('نگاشت کلیدهای به‌روزرسانی معتبر نیست.');
                }
                foreach ($renames as $from => $target) {
                    if (! is_string($from) || ! is_string($target) || trim($from) === '' || trim($target) === ''
                        || $from === $target || mb_strlen($target) > 100) {
                        throw new InvalidArgumentException('نام کلید به‌روزرسانی معتبر نیست.');
                    }
                }
            }
        }

        if (! is_array($permissionLabels)) {
            throw new InvalidArgumentException("Plugin [{$id}] field [permission_labels] must be an object.");
        }

        $normalizedLabels = [];

        foreach ($permissionLabels as $permission => $label) {
            if (is_string($permission) && is_string($label) && trim($label) !== '') {
                $normalizedLabels[$permission] = trim($label);
            }
        }

        return new self(
            id: $id,
            name: trim($name),
            type: $type,
            version: trim($version),
            scopes: $scopes,
            permissions: $permissions,
            requires: array_filter([
                'kada' => $requiresKada,
                'plugins' => $requiresPlugins,
            ], fn (mixed $value): bool => $value !== null),
            conflicts: $conflicts,
            provider: is_string($provider) && trim($provider) !== '' ? trim($provider) : null,
            description: is_string($description) && trim($description) !== '' ? trim($description) : null,
            official: (bool) ($data['official'] ?? false),
            mandatory: (bool) ($data['mandatory'] ?? false),
            permissionLabels: $normalizedLabels,
            settingsSchema: $settingsSchema,
            upgrades: $data['upgrades'] ?? [],
            legacySettings: ($data['legacy_settings'] ?? false) === true,
        );
    }

    /**
     * @return array<int, PluginScope>
     */
    private static function parseScopes(string $id, mixed $scopes): array
    {
        if (! is_array($scopes) || $scopes === []) {
            throw new InvalidArgumentException("Plugin [{$id}] must declare at least one scope.");
        }

        $parsed = [];

        foreach ($scopes as $scope) {
            if (! is_string($scope)) {
                throw new InvalidArgumentException("Plugin [{$id}] has an invalid scope.");
            }

            $enum = PluginScope::tryFrom($scope);

            if ($enum === null) {
                throw new InvalidArgumentException("Plugin [{$id}] has unknown scope [{$scope}].");
            }

            $parsed[$enum->value] = $enum;
        }

        return array_values($parsed);
    }

    /**
     * @return array<int, string>
     */
    private static function parseStringList(string $id, string $field, mixed $value): array
    {
        if (! is_array($value)) {
            throw new InvalidArgumentException("Plugin [{$id}] field [{$field}] must be an array.");
        }

        foreach ($value as $item) {
            if (! is_string($item) || trim($item) === '') {
                throw new InvalidArgumentException("Plugin [{$id}] field [{$field}] must contain only non-empty strings.");
            }
        }

        return array_values(array_unique($value));
    }

    public function allowsScope(PluginScope $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'type' => $this->type->value,
            'version' => $this->version,
            'description' => $this->description,
            'scopes' => array_map(fn (PluginScope $scope): string => $scope->value, $this->scopes),
            'permissions' => $this->permissions,
            'requires' => $this->requires,
            'conflicts' => $this->conflicts,
            'provider' => $this->provider,
            'official' => $this->official,
            'mandatory' => $this->mandatory,
            'permission_labels' => $this->permissionLabels,
            'settings' => $this->settingsSchema,
            'legacy_settings' => $this->legacySettings,
            'upgrades' => $this->upgrades,
        ];
    }
}
