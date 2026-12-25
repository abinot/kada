<?php

namespace Modules\Plugins\Livewire;

use App\Core\Plugins\PluginManager;
use App\Enums\PluginScope;
use App\Enums\TeamRole;
use App\Models\Plugin;
use App\Models\PluginActivation;
use App\Models\Team;
use App\Support\TeamContext;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Throwable;

#[Layout('layouts.app')]
#[Title('مدیریت افزونه‌ها')]
class PluginManagerPanel extends Component
{
    public ?Team $team = null;

    public string $error = '';

    /**
     * @var array<int, array<string, mixed>>
     */
    public array $plugins = [];

    public ?string $editingSettingsSlug = null;

    public string $settingsJson = '{}';

    public string $settingsError = '';

    /**
     * Persian labels for the permissions shipped by the core plugins.
     *
     * @var array<string, string>
     */
    private const PERMISSION_LABELS = [
        'records.read' => 'خواندن داده',
        'records.write' => 'نوشتن روی داده',
        'records.create' => 'ساخت داده',
        'records.update' => 'ویرایش داده',
        'records.delete' => 'حذف داده',
        'frameworks.read' => 'خواندن چهارچوب‌ها',
        'frameworks.write' => 'نوشتن روی چهارچوب‌ها',
        'frameworks.apply' => 'اعمال چهارچوب',
        'reminders.read' => 'دیدن یادآورها',
        'reminders.write' => 'مدیریت یادآورها',
    ];

    public function mount(): void
    {
        $team = TeamContext::resolve();

        abort_if(! $team, 403);

        $role = auth()->user()?->teamRole($team);

        abort_unless($role && $role->isAtLeast(TeamRole::Admin), 403);

        $this->team = $team;
        $this->refreshPlugins();
    }

    public function refreshPlugins(): void
    {
        if (! $this->team) {
            return;
        }

        try {
            $manager = app(PluginManager::class);
            $manager->sync();
            $this->loadPlugins($manager);
            $this->error = '';
        } catch (Throwable $exception) {
            $this->plugins = [];
            $this->error = 'دریافت فهرست افزونه‌ها انجام نشد: '.$exception->getMessage();
        }
    }

    public function toggleActivation(string $slug): void
    {
        if (! $this->team) {
            return;
        }

        $manager = app(PluginManager::class);

        try {
            $plugin = Plugin::query()->where('slug', $slug)->firstOrFail();

            if ($plugin->isModule()) {
                Flux::toast(variant: 'danger', text: 'ماژول‌های اجباری قابل غیرفعال‌سازی نیستند.');

                return;
            }

            $existing = $this->rawTeamActivation($plugin);
            $settings = $existing?->settings ?? [];

            if ($existing && $existing->enabled) {
                $manager->deactivate($slug, PluginScope::Team, $this->team->id);
                Flux::toast(variant: 'success', text: "افزونه «{$plugin->name}» برای این تیم غیرفعال شد.");
            } else {
                $permissions = $existing
                    ? ($existing->permissions ?? [])
                    : ($plugin->manifest['permissions'] ?? []);

                $manager->activate(
                    $slug,
                    PluginScope::Team,
                    $this->team->id,
                    $settings,
                    $permissions,
                );
                Flux::toast(variant: 'success', text: "افزونه «{$plugin->name}» برای این تیم فعال شد.");
            }

            $this->loadPlugins($manager);
            $this->error = '';
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();
            Flux::toast(variant: 'danger', text: $exception->getMessage());
        }
    }

    public function togglePermission(string $slug, string $permission): void
    {
        if (! $this->team) {
            return;
        }

        $manager = app(PluginManager::class);

        try {
            $plugin = Plugin::query()->where('slug', $slug)->firstOrFail();
            $activation = $this->rawTeamActivation($plugin);

            if (! $activation || ! $activation->enabled) {
                throw new \RuntimeException('اول افزونه را برای این تیم فعال کن.');
            }

            $allowed = $plugin->manifest['permissions'] ?? [];

            if (! in_array($permission, $allowed, true)) {
                throw new \RuntimeException('این مجوز در مانیفست افزونه تعریف نشده است.');
            }

            $permissions = $activation->permissions ?? [];

            if (in_array($permission, $permissions, true)) {
                $permissions = array_values(array_diff($permissions, [$permission]));
            } else {
                $permissions[] = $permission;
            }

            $manager->activate(
                $slug,
                PluginScope::Team,
                $this->team->id,
                $activation->settings ?? [],
                array_values(array_unique($permissions)),
            );

            $this->loadPlugins($manager);
            $this->error = '';
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();
            Flux::toast(variant: 'danger', text: $exception->getMessage());
        }
    }

    public function openSettings(string $slug): void
    {
        if (! $this->team) {
            return;
        }

        $plugin = Plugin::query()->where('slug', $slug)->first();

        if (! $plugin || $plugin->isModule()) {
            return;
        }

        $this->editingSettingsSlug = $slug;
        $this->settingsError = '';
        $settings = $this->rawTeamActivation($plugin)?->settings ?? [];
        $this->settingsJson = json_encode($settings ?: (object) [], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    }

    public function closeSettings(): void
    {
        $this->editingSettingsSlug = null;
        $this->settingsError = '';
    }

    public function saveSettings(): void
    {
        if (! $this->team || $this->editingSettingsSlug === null) {
            return;
        }

        $this->settingsError = '';

        try {
            $rawSettings = $this->settingsJson === '' ? '{}' : $this->settingsJson;
            $decodedObject = json_decode($rawSettings, false, 512, JSON_THROW_ON_ERROR);

            if (! $decodedObject instanceof \stdClass) {
                throw new \RuntimeException('تنظیمات باید یک شیء JSON باشد.');
            }

            $decoded = json_decode($rawSettings, true, 512, JSON_THROW_ON_ERROR);

            if (! is_array($decoded)) {
                throw new \RuntimeException('تنظیمات باید یک شیء JSON باشد.');
            }

            $plugin = Plugin::query()->where('slug', $this->editingSettingsSlug)->firstOrFail();
            $manager = app(PluginManager::class);
            $activation = $this->rawTeamActivation($plugin);
            $enabled = $activation ? (bool) $activation->enabled : true;
            $permissions = $activation?->permissions ?? ($plugin->manifest['permissions'] ?? []);

            $manager->activate(
                $plugin->slug,
                PluginScope::Team,
                $this->team->id,
                $decoded,
                $permissions,
            );

            if (! $enabled && $activation) {
                $manager->deactivate($plugin->slug, PluginScope::Team, $this->team->id);
            }

            $this->editingSettingsSlug = null;
            $this->loadPlugins($manager);
            Flux::toast(variant: 'success', text: "تنظیمات «{$plugin->name}» ذخیره شد.");
        } catch (\JsonException) {
            $this->settingsError = 'تنظیمات باید JSON معتبر باشد.';
        } catch (Throwable $exception) {
            $this->settingsError = $exception->getMessage();
        }
    }

    public function permissionLabel(string $permission): string
    {
        $plugin = Plugin::query()->where('slug', explode('.', $permission)[0])->first();
        $custom = is_array($plugin?->manifest['permission_labels'] ?? null)
            ? $plugin->manifest['permission_labels']
            : [];

        if (isset($custom[$permission]) && is_string($custom[$permission])) {
            return $custom[$permission];
        }

        return self::PERMISSION_LABELS[$permission] ?? $permission;
    }

    public function render(): View
    {
        return view()->file(dirname(__DIR__).'/resources/views/livewire/plugin-manager-panel.blade.php');
    }

    private function loadPlugins(PluginManager $manager): void
    {
        if (! $this->team) {
            return;
        }

        /** @var Collection<int, Plugin> $plugins */
        $plugins = Plugin::query()
            ->orderByRaw("CASE WHEN type = 'module' THEN 0 ELSE 1 END")
            ->orderBy('name')
            ->get();

        $rows = [];

        foreach ($plugins as $plugin) {
            $manifest = $plugin->manifest ?? [];
            $scopes = $manifest['scopes'] ?? [];
            $permissions = $manifest['permissions'] ?? [];
            $activation = $this->rawTeamActivation($plugin);
            $effective = $manager->activationFor($plugin->slug, PluginScope::Team, $this->team->id);
            $granted = $activation?->permissions ?? [];

            $rows[] = [
                'id' => $plugin->id,
                'slug' => $plugin->slug,
                'name' => $plugin->name,
                'description' => $plugin->description ?? ($manifest['description'] ?? ''),
                'type' => $plugin->type->value,
                'type_label' => $plugin->isModule() ? 'ماژول اجباری' : 'افزونه',
                'version' => $plugin->version,
                'is_module' => $plugin->isModule(),
                'supports_team' => in_array(PluginScope::Team->value, $scopes, true),
                'team_active' => (bool) ($activation && $activation->enabled),
                'effective_active' => $effective !== null,
                'global_fallback' => $effective !== null
                    && (! $activation || ! $activation->enabled)
                    && $effective->scope_type === PluginScope::Global,
                'permissions' => array_map(
                    fn (string $permission): array => [
                        'name' => $permission,
                        'label' => $this->permissionLabelForManifest($permission, $manifest),
                        'granted' => in_array($permission, $granted, true),
                    ],
                    $permissions,
                ),
                'official' => (bool) ($manifest['official'] ?? false),
                'mandatory' => (bool) ($manifest['mandatory'] ?? false),
                'has_settings' => ! $plugin->isModule() && (($activation?->settings ?? []) !== [] || $plugin->slug === 'framework' || $plugin->slug === 'reminder'),
                'requires' => $manifest['requires']['plugins'] ?? [],
            ];
        }

        $this->plugins = $rows;
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function permissionLabelForManifest(string $permission, array $manifest): string
    {
        $custom = is_array($manifest['permission_labels'] ?? null) ? $manifest['permission_labels'] : [];

        if (isset($custom[$permission]) && is_string($custom[$permission])) {
            return $custom[$permission];
        }

        return self::PERMISSION_LABELS[$permission] ?? $permission;
    }

    private function rawTeamActivation(Plugin $plugin): ?PluginActivation
    {
        if (! $this->team) {
            return null;
        }

        return PluginActivation::query()
            ->where('plugin_id', $plugin->id)
            ->where('scope_key', PluginScope::Team->scopeKey($this->team->id))
            ->first();
    }
}
