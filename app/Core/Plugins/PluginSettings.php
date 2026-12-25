<?php

namespace App\Core\Plugins;

use App\Enums\PluginScope;
use App\Models\PluginActivation;
use App\Models\Project;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class PluginSettings
{
    /** @param array<array-key, mixed> $schema */
    public static function assertSchema(array $schema, bool $nested = false): void
    {
        foreach ($schema as $key => $field) {
            $type = $field['type'] ?? 'string';
            if (! is_string($key) || ! preg_match('/^[a-zA-Z][a-zA-Z0-9_-]*$/D', $key) || ! is_array($field)
                || ! in_array($type, ['string', 'integer', 'number', 'boolean', 'select', 'project', 'secret', 'url', 'list'], true)
                || ($type === 'select' && ! is_array($field['options'] ?? null))
                || ($type === 'secret' && ($nested || isset($field['default'])))) {
                throw new InvalidArgumentException('ساختار تنظیمات افزونه معتبر نیست.');
            }

            if ($type === 'list') {
                if ($nested || ! is_array($field['fields'] ?? null) || $field['fields'] === []) {
                    throw new InvalidArgumentException('ساختار فهرست تنظیمات معتبر نیست.');
                }
                self::assertSchema($field['fields'], true);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    public static function defaults(array $schema): array
    {
        $defaults = [];
        foreach ($schema as $key => $field) {
            if (array_key_exists('default', $field)) {
                $defaults[$key] = $field['default'];
            }
        }

        return $defaults;
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    public function validate(PluginManifest $manifest, PluginActivation $activation, array $settings): array
    {
        $schema = $manifest->settingsSchema;
        if ($schema === []) {
            return $settings;
        }

        $legacy = $manifest->legacySettings ? array_diff_key($settings, $schema) : [];
        $settings = array_diff_key($settings, $legacy) + self::defaults($schema);
        $rules = ['settings' => ['array:'.implode(',', array_keys($schema))]];
        $labels = ['settings' => 'تنظیمات'];
        $changedSecrets = [];
        $projects = [];

        foreach ($schema as $key => $field) {
            $path = 'settings.'.$key;
            $type = $field['type'] ?? 'string';
            $labels[$path] = $field['label'] ?? $key;
            if ($type === 'project' && filled($settings[$key] ?? null)) {
                $projects[$path] = $settings[$key];
            }
            if ($type === 'secret') {
                $stored = $activation->settings[$key] ?? null;
                if (($settings[$key] ?? '') === '' || $settings[$key] === $stored) {
                    $settings[$key] = $stored;
                    $rules[$path] = [($field['required'] ?? false) ? 'required' : 'nullable', 'string'];

                    continue;
                }
                $changedSecrets[] = $key;
            }
            $rules[$path] = $this->rules($field);
            if ($type !== 'list') {
                continue;
            }

            $fields = $field['fields'];
            $rules[$path.'.*'] = ['array:'.implode(',', array_keys($fields))];
            if (is_array($settings[$key] ?? null)) {
                foreach ($settings[$key] as $index => $row) {
                    if (is_array($row)) {
                        $settings[$key][$index] += self::defaults($fields);
                    }
                }
            }
            foreach ($fields as $name => $child) {
                $rules[$path.'.*.'.$name] = $this->rules($child);
                $labels[$path.'.*.'.$name] = $child['label'] ?? $name;
                if (($child['type'] ?? '') === 'project' && is_array($settings[$key] ?? null)) {
                    foreach ($settings[$key] as $index => $row) {
                        if (filled($row[$name] ?? null)) {
                            $projects[$path.'.'.$index.'.'.$name] = $row[$name];
                        }
                    }
                }
            }
        }

        Validator::make(['settings' => $settings], $rules, [
            'required' => 'وارد کردن «:attribute» الزامی است.',
            'in' => 'گزینهٔ «:attribute» معتبر نیست.',
            'integer' => '«:attribute» باید عدد صحیح باشد.',
            'numeric' => '«:attribute» باید عدد باشد.',
            'min' => 'کمینهٔ مجاز برای «:attribute» برابر :min است.',
            'max' => 'بیشینهٔ مجاز برای «:attribute» برابر :max است.',
            'uuid' => 'شناسهٔ «:attribute» معتبر نیست.',
            'url' => 'برای «:attribute» نشانی HTTPS معتبر وارد کنید.',
            'string' => '«:attribute» باید متن باشد.',
            'boolean' => 'مقدار «:attribute» باید روشن یا خاموش باشد.',
            'array' => 'کلیدهای «:attribute» نامعتبر است.',
            'list' => '«:attribute» باید فهرست باشد.',
        ], $labels)->validate();

        if ($projects !== []) {
            $allowed = Project::query()->where('team_id', $activation->scope_id)->whereIn('uuid', $projects)->get()->keyBy('uuid');
            $actor = auth()->user();
            foreach (array_unique($projects) as $path => $uuid) {
                $project = $allowed->get($uuid);
                if ($activation->scope_type !== PluginScope::Team || ! $project || ($actor && ! $actor->can('update', $project))) {
                    throw ValidationException::withMessages([$path => 'پروژه در این میزکار پیدا نشد.']);
                }
            }
        }

        $settings = $this->normalize($settings, $schema) + $legacy;
        app(PluginHooks::class)->validateSettings($manifest->id, $settings, $activation->settings ?? []);
        foreach ($changedSecrets as $key) {
            $settings[$key] = Crypt::encryptString($settings[$key]);
        }

        return $settings;
    }

    /**
     * @param  array<string, mixed>  $field
     * @return list<mixed>
     */
    private function rules(array $field): array
    {
        $type = $field['type'] ?? 'string';
        $options = $field['options'] ?? [];
        $constraints = match ($type) {
            'boolean' => ['boolean'],
            'integer' => ['integer'],
            'number' => ['numeric'],
            'select' => ['string', Rule::in(array_is_list($options) ? $options : array_keys($options))],
            'project' => ['uuid'],
            'url' => ['string', 'url:https', 'max:2048'],
            'list' => ['array', 'list', 'max:'.($field['max'] ?? 20)],
            default => ['string', 'max:'.($field['max'] ?? 500)],
        };
        if (isset($field['max']) && in_array($type, ['integer', 'number'], true)) {
            $constraints[] = 'max:'.$field['max'];
        }
        if (isset($field['min'])) {
            $constraints[] = 'min:'.$field['min'];
        }

        return ['bail', ($field['required'] ?? false) ? 'required' : 'nullable', ...$constraints];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private function normalize(array $settings, array $schema): array
    {
        foreach ($settings as $key => $value) {
            $type = $schema[$key]['type'] ?? 'string';
            if ($value === null || $value === '') {
                unset($settings[$key]);

                continue;
            }
            $settings[$key] = match ($type) {
                'boolean' => (bool) $value,
                'integer' => (int) $value,
                'number' => (float) $value,
                'list' => array_map(fn (array $row): array => $this->normalize($row, $schema[$key]['fields']), $value),
                default => $value,
            };
        }

        return $settings;
    }
}
