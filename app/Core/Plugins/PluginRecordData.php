<?php

namespace App\Core\Plugins;

use App\Models\Record;
use App\Models\RecordValue;
use InvalidArgumentException;

/**
 * ذخیره‌سازی مشترک داده‌ی افزونه‌ها در جدول record_values.
 *
 * هر ردیف با plugin_slug به افزونه‌ی مالک نسبت داده می‌شود و
 * مقدارهای عادی رکورد (plugin_slug = null) جدا می‌مانند.
 */
class PluginRecordData
{
    public function get(Record $record, string $pluginSlug, string $key, mixed $default = null): mixed
    {
        $row = $this->find($record, $pluginSlug, $key);

        if (! $row) {
            return $default;
        }

        return $row->typedValue() ?? $default;
    }

    /**
     * @return array<string, mixed>
     */
    public function all(Record $record, string $pluginSlug): array
    {
        $slug = $this->validateSlug($pluginSlug);

        return $record->pluginValues($slug)
            ->orderBy('sort_order')
            ->get()
            ->mapWithKeys(fn (RecordValue $row) => [$row->key => $row->typedValue()])
            ->all();
    }

    public function set(
        Record $record,
        string $pluginSlug,
        string $key,
        mixed $value,
        string $type = 'auto',
    ): RecordValue {
        $slug = $this->validateSlug($pluginSlug);
        $key = $this->validateKey($key);

        $row = $record->pluginValues($slug)->where('key', $key)->first();

        if ($row) {
            $row->updateValue($value, $type);

            return $row->fresh();
        }

        $row = $record->pluginValues($slug)->create([
            'plugin_slug' => $slug,
            'parent_id' => null,
            'key' => $key,
            'value_type' => $type !== 'auto' ? $type : 'string',
            'sort_order' => 0,
            'kind' => 'plugin',
        ]);
        $row->updateValue($value, $type);

        return $row->fresh();
    }

    public function remove(Record $record, string $pluginSlug, string $key): bool
    {
        $row = $this->find($record, $pluginSlug, $key);

        if (! $row) {
            return false;
        }

        $row->delete();

        return true;
    }

    public function clear(Record $record, string $pluginSlug): int
    {
        $slug = $this->validateSlug($pluginSlug);

        return $record->pluginValues($slug)->delete();
    }

    private function find(Record $record, string $pluginSlug, string $key): ?RecordValue
    {
        $slug = $this->validateSlug($pluginSlug);
        $key = $this->validateKey($key);

        return $record->pluginValues($slug)->where('key', $key)->first();
    }

    private function validateSlug(string $slug): string
    {
        if (! preg_match('/^[a-z0-9][a-z0-9_-]*$/', $slug) || strlen($slug) > 64) {
            throw new InvalidArgumentException("Invalid plugin slug [{$slug}].");
        }

        return $slug;
    }

    private function validateKey(string $key): string
    {
        if ($key === '' || mb_strlen($key) > 100 || str_contains($key, "\0")) {
            throw new InvalidArgumentException('Plugin data key must be 1 to 100 characters.');
        }

        return $key;
    }
}
