<?php

namespace App\Models;

use Database\Factories\RecordFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Record extends Model
{
    /** @use HasFactory<RecordFactory> */
    use HasFactory, HasUuids, SoftDeletes;

    protected $fillable = [
        'uuid',
        'title',
        'note',
        'created_by',
        'import_batch_id',
        'import_source',
    ];

    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    // ---------- روابط ----------

    /**
     * پروژه‌هایی که این رکورد در آن‌ها حضور دارد
     */
    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class, 'project_record')
            ->withPivot(['added_by', 'is_active'])
            ->withTimestamps();
    }

    /**
     * همه‌ی مقادیر عادی رکورد (ریشه + فرزندان) — بدون داده‌ی افزونه‌ها
     */
    public function values(): HasMany
    {
        return $this->hasMany(RecordValue::class)->whereNull('plugin_slug');
    }

    /**
     * داده‌های متعلق به یک افزونه در همین جدول مشترک
     */
    public function pluginValues(string $pluginSlug): HasMany
    {
        return $this->hasMany(RecordValue::class)->where('plugin_slug', $pluginSlug);
    }

    /**
     * فقط ریشه‌ها (والد ندارند)
     */
    public function rootValues(): HasMany
    {
        return $this->values()
            ->whereNull('parent_id')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function histories(): HasMany
    {
        return $this->hasMany(RecordHistory::class)->orderBy('id');
    }

    /**
     * @return array{title: string|null, note: string|null, data: array<string, mixed>}
     */
    public function historySnapshot(): array
    {
        $this->unsetRelation('values');
        $this->unsetRelation('rootValues');

        return [
            'title' => $this->title,
            'note' => $this->note,
            'data' => $this->flatData,
        ];
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    public function logHistory(string $action, array $changes = [], ?User $user = null): ?RecordHistory
    {
        if (! $this->exists) {
            return null;
        }

        $user ??= auth()->user();
        $userId = $user?->id;

        if (! $userId && in_array($action, ['created', 'imported'], true)) {
            $userId = $this->created_by;
        }

        $userName = $user?->name;

        if (! $userName && $userId) {
            $userName = User::query()->whereKey($userId)->value('name');
        }

        return $this->histories()->create([
            'user_id' => $userId,
            'user_name' => $userName ?: 'سیستم',
            'action' => $action,
            'changes' => $changes,
            'created_at' => now(),
        ]);
    }

    /**
     * @param  array{title: string|null, note: string|null, data: array<string, mixed>}  $before
     */
    public function logChanges(array $before, string $action = 'updated', ?User $user = null): ?RecordHistory
    {
        $after = $this->historySnapshot();
        $changes = [];

        foreach (['title', 'note'] as $field) {
            $old = $before[$field] ?? null;
            $new = $after[$field] ?? null;

            if ($old !== $new) {
                $changes[$field] = ['old' => $old, 'new' => $new];
            }
        }

        $beforeData = $before['data'] ?? [];
        $afterData = $after['data'] ?? [];
        $keys = array_values(array_unique(array_merge(array_keys($beforeData), array_keys($afterData))));

        foreach ($keys as $key) {
            $oldExists = array_key_exists($key, $beforeData);
            $newExists = array_key_exists($key, $afterData);
            $old = $oldExists ? $beforeData[$key] : null;
            $new = $newExists ? $afterData[$key] : null;

            if ($oldExists !== $newExists || $old !== $new) {
                $changes['data.'.$key] = ['old' => $old, 'new' => $new];
            }
        }

        if ($changes === []) {
            return null;
        }

        return $this->logHistory($action, $changes, $user);
    }

    // ---------- API داده ----------

    /**
     * همه‌ی مقادیر به صورت آرایه‌ی تودرتو
     * استفاده: $record->data
     *
     * خروجی نمونه:
     * [
     *   'name' => [
     *     'value' => 'رضا',
     *     'prefix_name' => 'دکتر',
     *     'mean_of_name' => '...',
     *   ],
     *   'age' => 30,
     * ]
     */
    public function getDataAttribute(): array
    {
        if ($this->relationLoaded('values')) {
            $grouped = $this->values
                ->sortBy(fn (RecordValue $value): array => [$value->sort_order, $value->id])
                ->groupBy(fn (RecordValue $value): string => $value->parent_id === null ? 'root' : (string) $value->parent_id);

            $build = function (RecordValue $node) use (&$build, $grouped): mixed {
                $children = $grouped->get((string) $node->id);
                $value = $node->typedValue();

                if (! $children || $children->isEmpty()) {
                    return $value;
                }

                $array = ['value' => $value];

                foreach ($children as $child) {
                    $array[$child->key] = $build($child);
                }

                return $array;
            };

            $result = [];

            foreach ($grouped->get('root', collect()) as $root) {
                $result[$root->key] = $build($root);
            }

            return $result;
        }

        $roots = $this->rootValues()->with('descendants')->get();

        return $roots->mapWithKeys(function (RecordValue $root) {
            return [$root->key => $this->nodeToArray($root)];
        })->all();
    }

    /**
     * فقط برگ‌ها با مسیر کامل
     * استفاده: $record->flatData
     *
     * خروجی: ['name' => 'رضا', 'name.prefix_name' => 'دکتر']
     */
    public function getFlatDataAttribute(): array
    {
        $result = [];

        foreach ($this->rootValues as $root) {
            $result = array_merge($result, $root->flattenTree());
        }

        return $result;
    }

    /**
     * خواندن یک مقدار با مسیر کامل
     * استفاده: $record->getValue('name')
     *          $record->getValue('name.prefix_name')
     */
    public function getValue(string $path, mixed $default = null): mixed
    {
        $parts = explode('.', $path);

        $current = $this->rootValues()
            ->where('key', array_shift($parts))
            ->first();

        if (! $current) {
            return $default;
        }

        foreach ($parts as $part) {
            $current = $current->children()->where('key', $part)->first();
            if (! $current) {
                return $default;
            }
        }

        return $current->typedValue() ?? $default;
    }

    /**
     * مقدار ریشه‌ی مشخص با کلید و ترتیب تکرار (برای مقادیر تکراری).
     */
    public function rootValueAt(string $key, int $occurrence = 0): ?RecordValue
    {
        $occurrence = max(0, $occurrence);

        if ($this->relationLoaded('values')) {
            $roots = $this->values
                ->whereNull('parent_id')
                ->where('key', $key)
                ->sortBy(fn (RecordValue $value) => [$value->sort_order, $value->id])
                ->values();

            return $roots->get($occurrence);
        }

        return $this->rootValues()
            ->where('key', $key)
            ->skip($occurrence)
            ->first();
    }

    /**
     * ست کردن یک مقدار (بدون ذخیره)
     * استفاده: $record->setValue('name', 'علی')
     *          $record->setValue('name.prefix_name', 'دکتر')
     */
    public function setValue(string $path, mixed $value, string $type = 'auto'): self
    {
        $parts = explode('.', $path);

        $parentId = null;
        foreach ($parts as $index => $part) {
            $isLast = ($index === count($parts) - 1);

            $existing = $this->values()
                ->where('parent_id', $parentId)
                ->where('key', $part)
                ->first();

            if ($isLast) {
                if ($existing) {
                    $existing->updateValue($value, $type);
                } else {
                    $node = $this->values()->create([
                        'parent_id' => $parentId,
                        'key' => $part,
                        'value_type' => $type !== 'auto' ? $type : $this->detectType($value),
                    ]);
                    $node->updateValue($value, $type);
                }
            } else {
                if (! $existing) {
                    $existing = $this->values()->create([
                        'parent_id' => $parentId,
                        'key' => $part,
                        'value_type' => 'string',
                    ]);
                }
                $parentId = $existing->id;
            }
        }

        return $this;
    }

    /**
     * همگام‌سازی همه‌ی مقادیر با آرایه
     * استفاده: $record->syncValues(['name' => 'علی', 'age' => 30])
     *          $record->syncValues(['name' => ['value' => 'علی', 'prefix_name' => 'دکتر']])
     */
    public function syncValues(array $data, ?int $parentId = null): void
    {
        foreach ($data as $key => $value) {
            // آیا مقدار خالی است؟
            $isEmpty = $value === null || $value === '' || $value === [];

            // اگر آرایه است و مقدار typed نیست (یعنی فرزندان دارد)
            if (is_array($value) && ! $this->isTypedArray($value)) {
                $node = $this->values()
                    ->where('parent_id', $parentId)
                    ->where('key', $key)
                    ->first();

                if (! $node) {
                    $node = $this->values()->create([
                        'parent_id' => $parentId,
                        'key' => $key,
                        'value_type' => 'string',
                    ]);
                }

                // اگر خود مقدار 'value' دارد
                if (array_key_exists('value', $value)) {
                    $node->updateValue($value['value']);
                }

                $children = $value;
                unset($children['value']);

                // اگر فرزندی نماند و مقدار هم خالی است، کل node را حذف کن
                if (empty($children) && (! isset($value['value']) || $value['value'] === null || $value['value'] === '')) {
                    $node->delete();

                    continue;
                }

                $this->syncValues($children, $node->id);

                continue;
            }

            // مقدار ساده
            if ($isEmpty) {
                // حذف node موجود (اگر هست)
                $this->values()
                    ->where('parent_id', $parentId)
                    ->where('key', $key)
                    ->delete();

                continue;
            }

            // مقدار غیرخالی
            $node = $this->values()
                ->where('parent_id', $parentId)
                ->where('key', $key)
                ->first();

            if ($node) {
                $node->updateValue($value);
            } else {
                $this->values()->create([
                    'parent_id' => $parentId,
                    'key' => $key,
                    'value_type' => $this->detectType($value),
                ])->updateValue($value);
            }
        }
    }

    /**
     * ذخیره‌ی ردیف‌های فرم به‌صورت ریشه‌های مستقل
     * از کلیدهای تکراری با مقدارهای متفاوت پشتیبانی می‌کند.
     *
     * @param  array<int, array{key?: string, value?: mixed, type?: string}>  $rows
     */
    public function syncRows(array $rows): void
    {
        $order = 0;

        foreach ($rows as $row) {
            $key = trim((string) ($row['key'] ?? ''));
            $value = $row['value'] ?? null;

            if ($key === '' || $value === null || $value === '' || $value === []) {
                continue;
            }

            $type = (string) ($row['type'] ?? 'auto');

            $node = $this->values()->create([
                'parent_id' => null,
                'key' => $key,
                'value_type' => 'string',
                'sort_order' => $order++,
            ]);

            $node->updateValue($value, $type);
        }

        $this->unsetRelation('values');
    }

    /**
     * حذف یک مقدار با مسیر
     */
    public function removeValue(string $path): void
    {
        $parts = explode('.', $path);

        $current = $this->rootValues()
            ->where('key', array_shift($parts))
            ->first();

        if (! $current) {
            return;
        }

        foreach ($parts as $part) {
            $current = $current->children()->where('key', $part)->first();
            if (! $current) {
                return;
            }
        }

        $current->delete();
    }

    // ---------- internal ----------

    protected function nodeToArray(RecordValue $node): mixed
    {
        $children = $node->relationLoaded('children')
            ? $node->children
            : $node->children()->with('descendants')->get();

        $value = $node->typedValue();

        if ($children->isEmpty()) {
            return $value;
        }

        $array = ['value' => $value];

        foreach ($children as $child) {
            $array[$child->key] = $this->nodeToArray($child);
        }

        return $array;
    }

    /**
     * تشخیص اینکه آرایه یک مقدار typed است یا مجموعه فرزندان
     * (مثلاً value_type=json یک آرایه ذخیره می‌کند)
     */
    protected function isTypedArray(array $value): bool
    {
        return isset($value['__type']);
    }

    protected function detectType(mixed $value): string
    {
        return match (true) {
            is_bool($value) => 'boolean',
            is_int($value) => 'integer',
            is_float($value) => 'decimal',
            $value instanceof \DateTimeInterface => 'datetime',
            is_array($value) => 'json',
            default => 'string',
        };
    }

    // ---------- boot ----------

    protected static function booted(): void
    {
        static::creating(function (Record $record) {
            if (empty($record->created_by) && auth()->check()) {
                $record->created_by = auth()->id();
            }
        });

        static::created(function (Record $record) {
            $changes = [];

            foreach (['title', 'note'] as $field) {
                $value = $record->{$field};

                if ($value !== null && $value !== '') {
                    $changes[$field] = ['old' => null, 'new' => $value];
                }
            }

            $record->logHistory($record->import_batch_id ? 'imported' : 'created', $changes);
        });
    }

    public function importBatch(): BelongsTo
    {
        return $this->belongsTo(ImportBatch::class);
    }
}
