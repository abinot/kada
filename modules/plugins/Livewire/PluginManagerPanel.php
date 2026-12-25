<?php

namespace Modules\Plugins\Livewire;

use App\Core\Plugins\PluginManager;
use App\Core\Plugins\PluginSettings;
use App\Enums\PluginScope;
use App\Enums\TeamRole;
use App\Models\Plugin;
use App\Models\PluginActivation;
use App\Models\Team;
use App\Support\TeamContext;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Throwable;

#[Layout('layouts.app')]
#[Title('مدیریت افزونه‌ها')]
class PluginManagerPanel extends Component
{
    #[Locked]
    public Team $team;

    public string $error = '';

    /**
     * @var array<int, array<string, mixed>>
     */
    #[Locked]
    public array $plugins = [];

    #[Locked]
    public ?string $editingSettingsSlug = null;

    /** @var array<string, mixed> */
    public array $settings = [];

    /** @var array<string, string> */
    #[Locked]
    public array $projects = [];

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

        $this->team = $team;
        $this->authorizeManager();
        $this->refreshPlugins();

        $slug = request()->query('settings');
        if (is_string($slug) && $slug !== '') {
            $this->openSettings($slug);
        }
    }

    public function hydrate(): void
    {
        $this->authorizeManager();
    }

    private function authorizeManager(): void
    {
        abort_unless(! $this->team->trashed() && auth()->user()?->teamRole($this->team)?->isAtLeast(TeamRole::Admin), 403);
    }

    public function refreshPlugins(): void
    {
        try {
            $this->loadPlugins();
            $this->error = '';
        } catch (Throwable $exception) {
            report($exception);
            $this->plugins = [];
            $this->error = 'دریافت فهرست افزونه‌ها انجام نشد. ساختار بسته‌های محلی را بررسی کنید.';
        }
    }

    public function installLocal(string $slug, bool $upgrade = false): void
    {
        try {
            app(PluginManager::class)->installLocal($slug, $upgrade);
            $this->closeSettings();
            $this->refreshPlugins();
            Flux::toast(variant: 'success', text: $upgrade ? 'نسخه و داده‌های افزونه به‌روزرسانی شدند.' : 'افزونه نصب شد.');
        } catch (Throwable $exception) {
            report($exception);
            $this->error = 'نصب یا به‌روزرسانی انجام نشد. نسخه و داده‌های بستهٔ محلی را بررسی کنید.';
        }
    }

    public function toggleActivation(string $slug): void
    {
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

            $this->loadPlugins();
            $this->error = '';
        } catch (Throwable $exception) {
            report($exception);
            $this->error = 'تغییر وضعیت انجام نشد. تنظیمات و پیش‌نیازهای افزونه را بررسی کنید.';
        }
    }

    public function togglePermission(string $slug, string $permission): void
    {
        $manager = app(PluginManager::class);

        try {
            $plugin = Plugin::query()->where('slug', $slug)->firstOrFail();
            $activation = $this->rawTeamActivation($plugin);

            if ($plugin->isModule() || ! $activation || ! $activation->enabled) {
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

            $this->loadPlugins();
            $this->error = '';
        } catch (Throwable $exception) {
            report($exception);
            $this->error = 'مجوز فقط برای افزونهٔ فعال و در محدودهٔ تعریف‌شده قابل تغییر است.';
        }
    }

    public function openSettings(string $slug): void
    {
        $plugin = Plugin::query()->where('slug', $slug)->first();

        if (! $plugin || $plugin->isModule() || ! in_array('team', $plugin->manifest['scopes'], true)) {
            return;
        }

        $this->closeSettings();
        $this->editingSettingsSlug = $slug;
        $settings = $this->rawTeamActivation($plugin)?->settings ?? [];
        $schema = $plugin->manifest['settings'] ?? [];
        if ($schema === [] || ($plugin->manifest['legacy_settings'] ?? false)) {
            $this->settingsJson = json_encode((object) array_diff_key($settings, $schema), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        }
        if ($schema === []) {
            return;
        }

        if (collect($schema)->contains(fn (array $field): bool => ($field['type'] ?? '') === 'project' || in_array('project', array_column($field['fields'] ?? [], 'type'), true))) {
            $this->projects = $this->team->projects()->orderBy('name')->pluck('name', 'uuid')->all();
        }

        foreach ($schema as $key => $field) {
            if ($field['hidden'] ?? false) {
                continue;
            }
            $this->settings[$key] = match ($field['type'] ?? 'string') {
                'secret' => '',
                'list' => $settings[$key] ?? $field['default'] ?? [],
                'boolean' => $settings[$key] ?? $field['default'] ?? false,
                default => $settings[$key] ?? $field['default'] ?? '',
            };
        }
    }

    public function closeSettings(): void
    {
        $this->editingSettingsSlug = null;
        $this->settingsError = '';
        $this->settingsJson = '{}';
        $this->settings = [];
        $this->projects = [];
        $this->resetValidation();
    }

    public function addRow(string $key): void
    {
        $field = $this->editingPlugin()->manifest['settings'][$key] ?? null;
        if (($field['type'] ?? '') === 'list' && ! ($field['hidden'] ?? false) && is_array($this->settings[$key] ?? null)
            && count($this->settings[$key] ?? []) < ($field['max'] ?? 20)) {
            $this->settings[$key][] = PluginSettings::defaults($field['fields']);
        }
    }

    public function removeRow(string $key, int $index): void
    {
        if (is_array($this->settings[$key] ?? null)) {
            unset($this->settings[$key][$index]);
            $this->settings[$key] = array_values($this->settings[$key]);
        }
    }

    public function saveSettings(): void
    {
        if ($this->editingSettingsSlug === null) {
            return;
        }

        $this->settingsError = '';
        $this->resetValidation();
        $plugin = $this->editingPlugin();

        try {
            DB::transaction(function () use ($plugin): void {
                $manager = app(PluginManager::class);
                $activation = $this->rawTeamActivation($plugin, true);
                $schema = $plugin->manifest['settings'] ?? [];
                $settings = $schema === [] ? [] : $this->settings;
                if ($schema === [] || ($plugin->manifest['legacy_settings'] ?? false)) {
                    $raw = $this->settingsJson === '' ? '{}' : $this->settingsJson;
                    if (! json_decode($raw, false, 32, JSON_THROW_ON_ERROR) instanceof \stdClass) {
                        throw ValidationException::withMessages(['settingsJson' => 'تنظیمات باید یک شیء JSON باشد.']);
                    }
                    $settings = json_decode($raw, true, 32, JSON_THROW_ON_ERROR) + $settings;
                }
                foreach ($schema as $key => $field) {
                    if ($field['hidden'] ?? false) {
                        $settings[$key] = $activation?->settings[$key] ?? $field['default'] ?? null;
                    }
                }
                $permissions = $activation ? ($activation->permissions ?? []) : $plugin->manifest['permissions'];
                $manager->activate($plugin->slug, PluginScope::Team, $this->team->id, $settings, $permissions);
                if ($activation && ! $activation->enabled) {
                    $manager->deactivate($plugin->slug, PluginScope::Team, $this->team->id);
                }
            });

            $this->closeSettings();
            $this->loadPlugins();
            Flux::toast(variant: 'success', text: "تنظیمات «{$plugin->name}» ذخیره شد.");
        } catch (\JsonException) {
            $this->settingsError = 'تنظیمات باید JSON معتبر باشد.';
        } catch (ValidationException $exception) {
            $this->settingsError = $exception->validator->errors()->first();
            $this->setErrorBag($exception->validator->errors());
        } catch (Throwable $exception) {
            report($exception);
            $this->settingsError = 'ذخیرهٔ تنظیمات انجام نشد.';
        } finally {
            foreach ($plugin->manifest['settings'] ?? [] as $key => $field) {
                if (($field['type'] ?? '') === 'secret') {
                    unset($this->settings[$key]);
                }
            }
        }
    }

    private function editingPlugin(): Plugin
    {
        $plugin = Plugin::query()->where('slug', $this->editingSettingsSlug)->firstOrFail();
        abort_if($plugin->isModule() || ! in_array('team', $plugin->manifest['scopes'], true), 403);

        return $plugin;
    }

    public function render(): View
    {
        return view()->file(dirname(__DIR__).'/resources/views/livewire/plugin-manager-panel.blade.php');
    }

    private function loadPlugins(): void
    {
        $available = app(PluginManager::class)->setup();
        $teamKey = PluginScope::Team->scopeKey($this->team->id);
        $plugins = Plugin::query()
            ->with(['activations' => fn ($query) => $query->whereIn('scope_key', [$teamKey, 'global'])])
            ->orderByRaw("CASE WHEN type = 'module' THEN 0 ELSE 1 END")
            ->orderBy('name')
            ->get()->keyBy('slug');

        foreach (array_diff_key($available, $plugins->all()) as $manifest) {
            $plugins->put($manifest->id, new Plugin(['slug' => $manifest->id, 'name' => $manifest->name,
                'version' => $manifest->version, 'type' => $manifest->type, 'manifest' => $manifest->toArray()]));
        }

        $rows = [];

        foreach ($plugins as $plugin) {
            $manifest = $plugin->manifest ?? [];
            $scopes = $manifest['scopes'] ?? [];
            $permissions = $manifest['permissions'] ?? [];
            $activations = $plugin->exists ? $plugin->activations->keyBy('scope_key') : collect();
            $activation = $activations->get($teamKey);
            $global = $activations->get('global');
            $local = $available[$plugin->slug] ?? null;
            $granted = $activation?->permissions ?? [];

            $rows[] = [
                'id' => $plugin->id,
                'slug' => $plugin->slug,
                'name' => $plugin->name,
                'description' => $plugin->description ?? ($manifest['description'] ?? ''),
                'type' => $plugin->type->value,
                'type_label' => $plugin->isModule() ? 'ماژول اجباری' : 'افزونه',
                'version' => $plugin->version,
                'installed' => $plugin->exists,
                'update' => $local && version_compare($local->version, $plugin->version, '>') ? $local->version : null,
                'is_module' => $plugin->isModule(),
                'supports_team' => in_array(PluginScope::Team->value, $scopes, true),
                'team_active' => (bool) ($activation && $activation->enabled),
                'global_fallback' => ! $activation?->enabled && $global?->enabled,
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
                'has_settings' => $plugin->exists && ! $plugin->isModule() && in_array('team', $scopes, true),
                'schema' => $manifest['settings'] ?? [],
                'legacy_settings' => $manifest['legacy_settings'] ?? false,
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

    private function rawTeamActivation(Plugin $plugin, bool $lock = false): ?PluginActivation
    {
        return PluginActivation::query()
            ->where('plugin_id', $plugin->id)
            ->where('scope_key', PluginScope::Team->scopeKey($this->team->id))
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first();
    }
}
