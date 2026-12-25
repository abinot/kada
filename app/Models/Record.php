<?php

namespace App\Models;

use App\Services\RecordFormula;
use Database\Factories\RecordFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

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

    /** @return list<string> */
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
     *
     * @return BelongsToMany<Project, $this>
     */
    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class, 'project_record')
            ->withPivot(['added_by', 'is_active'])
            ->withTimestamps();
    }

    /**
     * همه‌ی مقادیر عادی رکورد (ریشه + فرزندان) — بدون داده‌ی افزونه‌ها
     *
     * @return HasMany<RecordValue, $this>
     */
    public function values(): HasMany
    {
        return $this->hasMany(RecordValue::class)->whereNull('plugin_slug');
    }

    /**
     * داده‌های متعلق به یک افزونه در همین جدول مشترک
     *
     * @return HasMany<RecordValue, $this>
     */
    public function pluginValues(string $pluginSlug): HasMany
    {
        return $this->hasMany(RecordValue::class)->where('plugin_slug', $pluginSlug);
    }

    /**
     * فقط ریشه‌ها (والد ندارند)
     *
     * @return HasMany<RecordValue, $this>
     */
    public function rootValues(): HasMany
    {
        return $this->values()
            ->whereNull('parent_id')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<RecordHistory, $this> */
    public function histories(): HasMany
    {
        return $this->hasMany(RecordHistory::class)->orderBy('id');
    }

    /** @return Collection<int, RecordValue> */
    public function valueTree(): Collection
    {
        $grouped = $this->values->sortBy([['sort_order', 'asc'], ['id', 'asc']])->groupBy('parent_id');
        foreach ($this->values as $node) {
            $node->setRelation('children', $grouped->get($node->id, new Collection));
        }

        return $grouped->get('', new Collection);
    }

    /**
     * Parent positions (rather than database ids) keep the tree restorable after edits.
     *
     * @return array{title: ?string, note: ?string, rows: list<array<string, mixed>>, data: array<string, mixed>}
     */
    public function historySnapshot(): array
    {
        $this->unsetRelation('values')->unsetRelation('rootValues');
        $rows = [];
        $walk = function (RecordValue $node, ?int $parent = null) use (&$walk, &$rows): void {
            $index = count($rows);
            $row = [
                'key' => $node->key, 'parent' => $parent, 'type' => $node->value_type,
                'value' => $node->formValue(), 'sort_order' => $node->sort_order,
                'kind' => $node->kind, 'label' => $node->label,
            ];
            if ($node->value_type === 'formula') {
                $row['result'] = $node->value_number;
            }
            if ($node->attachment_token) {
                $row['token'] = $node->attachment_token;
            }
            $rows[] = $row;
            foreach ($node->children as $child) {
                $walk($child, $index);
            }
        };
        foreach ($this->valueTree() as $root) {
            $walk($root);
        }

        return [
            'title' => $this->title,
            'note' => $this->note,
            'rows' => $rows,
            'data' => array_map(fn (array $row): mixed => $row['value'], RecordHistory::indexedRows($rows)),
        ];
    }

    public function completeInitialHistory(): void
    {
        $initial = $this->histories()->reorder('id', 'desc')->first();
        if ($initial && in_array($initial->action, ['created', 'imported'], true) && $initial->snapshot === null) {
            $snapshot = $this->historySnapshot();
            unset($snapshot['data']);
            $initial->update(['snapshot' => $snapshot, 'changes' => RecordHistory::diff([], $snapshot)]);
        }
    }

    /**
     * @param  array<string, mixed>  $changes
     * @param  array<string, mixed>|null  $snapshot
     */
    public function logHistory(string $action, array $changes = [], ?User $user = null, ?array $snapshot = null): ?RecordHistory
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

        unset($snapshot['data']);

        return $this->histories()->create([
            'user_id' => $userId,
            'user_name' => $userName ?: 'سیستم',
            'action' => $action,
            'changes' => $changes,
            'snapshot' => $snapshot,
            'created_at' => now(),
        ]);
    }

    /**
     * @param  array{title: ?string, note: ?string, rows: list<array<string, mixed>>, data: array<string, mixed>}  $before
     * @param  array<string, array{old: mixed, new: mixed}>  $additionalChanges
     */
    public function logChanges(array $before, string $action = 'updated', ?User $user = null, array $additionalChanges = []): ?RecordHistory
    {
        $after = $this->historySnapshot();
        $changes = RecordHistory::diff($before, $after) + $additionalChanges;

        if ($changes === []) {
            return null;
        }

        $previous = $this->histories()->reorder('id', 'desc')->first();
        unset($before['data']);
        if ($previous && ! $previous->snapshot && in_array($previous->action, ['created', 'imported'], true)
            && ($previous->changes['title']['new'] ?? null) === $before['title']
            && ($previous->changes['note']['new'] ?? null) === $before['note']) {
            $previous->update(['snapshot' => $before]);
        } elseif (! $previous?->snapshot || $previous->snapshot != $before) {
            $this->logHistory('baseline', [], $user, $before);
        }

        return $this->logHistory($action, $changes, $user, $after);
    }

    /** @return array<string, list<int|string>> */
    public function numericFields(): array
    {
        $fields = [];
        foreach ($this->values as $node) {
            if ($node->isRoot() && in_array($node->value_type, ['integer', 'decimal'], true) && $node->value_number !== null) {
                $fields[$node->key][] = $node->typedValue();
            }
        }

        return $fields;
    }

    public function recalculateFormulas(): void
    {
        $this->unsetRelation('values');
        $numbers = $this->numericFields();
        foreach ($this->values->where('value_type', 'formula') as $node) {
            try {
                $node->update(['value_number' => (new RecordFormula)->evaluate((string) $node->value_text, $numbers)]);
            } catch (InvalidArgumentException $exception) {
                throw ValidationException::withMessages(['formula' => $node->key.': '.$exception->getMessage()]);
            }
        }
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
     *
     * @return array<string, mixed>
     */
    public function getDataAttribute(): array
    {
        $grouped = [];
        foreach ($this->valueTree() as $root) {
            $grouped[$root->key][] = $this->nodeToArray($root);
        }

        return array_map(static fn (array $values): mixed => count($values) > 1 ? $values : $values[0], $grouped);
    }

    /**
     * فقط برگ‌ها با مسیر کامل
     * استفاده: $record->flatData
     *
     * خروجی: ['name' => 'رضا', 'name.prefix_name' => 'دکتر']
     *
     * @return array<string, mixed>
     */
    public function getFlatDataAttribute(): array
    {
        $result = [];
        $counts = [];
        foreach ($this->valueTree() as $root) {
            foreach ($root->flattenTree() as $key => $value) {
                $occurrence = $counts[$key] = ($counts[$key] ?? 0) + 1;
                $result[$key.($occurrence > 1 ? '#'.$occurrence : '')] = $value;
            }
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

        if ($this->relationLoaded('values') || $this->relationLoaded('rootValues')) {
            $roots = ($this->relationLoaded('values') ? $this->values : $this->rootValues)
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
        $this->unsetRelation('values')->unsetRelation('rootValues');
        $parts = explode('.', $path);

        $parentId = null;
        foreach ($parts as $index => $part) {
            $isLast = ($index === count($parts) - 1);

            $existing = $this->values()
                ->where('parent_id', $parentId)
                ->where('key', $part)->orderBy('sort_order')->orderBy('id')
                ->first();

            if ($isLast) {
                if ($existing) {
                    $existing->updateValue($value, $type);
                } else {
                    $node = $this->values()->make([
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
     *
     * @param  array<string, mixed>  $data
     */
    public function syncValues(array $data, ?int $parentId = null): void
    {
        $this->unsetRelation('values')->unsetRelation('rootValues');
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
                if (empty($children) && (! isset($value['value']) || $value['value'] === '')) {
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
                $this->values()->make([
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
        $formulas = [];

        foreach ($rows as $row) {
            $key = trim((string) ($row['key'] ?? ''));
            $value = $row['value'] ?? null;

            if ($key === '' || $value === null || $value === '' || $value === []) {
                continue;
            }

            $type = (string) ($row['type'] ?? 'auto');

            $node = $this->values()->make([
                'parent_id' => null,
                'key' => $key,
                'value_type' => 'string',
                'sort_order' => $order++,
            ]);

            if ($type === 'formula') {
                $formulas[] = [$node, $value];
            } else {
                $node->updateValue($value, $type);
            }
        }

        $this->unsetRelation('values')->unsetRelation('rootValues');
        foreach ($formulas as [$node, $value]) {
            $node->setRelation('record', $this)->updateValue($value, 'formula');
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
        $this->unsetRelation('values')->unsetRelation('rootValues');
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
     *
     * @param  array<mixed>  $value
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
        static::forceDeleted(function (Record $record): void {
            if (! Str::isUuid($record->uuid)) {
                return;
            }
            $directory = 'record-files/'.$record->uuid;
            DB::afterCommit(static fn (): bool => Storage::disk('local')->deleteDirectory($directory));
        });

        static::creating(function (Record $record): void {
            if (empty($record->created_by) && auth()->check()) {
                $record->creator()->associate(auth()->user());
            }
        });

        static::created(function (Record $record): void {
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

    /** @return BelongsTo<ImportBatch, $this> */
    public function importBatch(): BelongsTo
    {
        return $this->belongsTo(ImportBatch::class);
    }
}
