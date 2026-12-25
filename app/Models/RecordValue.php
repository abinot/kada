<?php

namespace App\Models;

use App\Services\RecordFields;
use App\Services\RecordFormula;
use Database\Factories\RecordValueFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use InvalidArgumentException;

class RecordValue extends Model
{
    /** @use HasFactory<RecordValueFactory> */
    use HasFactory;

    protected $fillable = [
        'record_id',
        'parent_id',
        'key',
        'label',
        'value_type',
        'value_string',
        'value_text',
        'value_number',
        'value_date',
        'value_boolean',
        'attachment_token',
        'sort_order',
        'kind',
        'plugin_slug',
    ];

    protected $casts = [
        'value_number' => 'decimal:6',
        'value_date' => 'datetime',
        'value_boolean' => 'boolean',
        'sort_order' => 'integer',
    ];

    protected $hidden = ['attachment_token'];

    public function attachmentPath(Record $record): string
    {
        if ($this->record_id !== $record->id || ! Str::isUuid($record->uuid) || ! Str::isUuid($this->attachment_token)) {
            throw new InvalidArgumentException('شناسهٔ فایل معتبر نیست.');
        }

        return 'record-files/'.$record->uuid.'/'.$this->attachment_token;
    }

    public function formValue(): mixed
    {
        return match ($this->value_type) {
            'date' => $this->value_date?->format('Y-m-d'),
            'datetime' => $this->value_date?->format('Y-m-d\TH:i:s'),
            'formula' => $this->value_text,
            default => $this->typedValue(),
        };
    }

    // ---------- روابط ----------

    /** @param  Builder<RecordValue>  $query */
    public function scopeCore(Builder $query): void
    {
        $query->whereNull('plugin_slug');
    }

    /** @param  Builder<RecordValue>  $query */
    public function scopeForPlugin(Builder $query, string $pluginSlug): void
    {
        $query->where('plugin_slug', $pluginSlug);
    }

    /** @return BelongsTo<Record, $this> */
    public function record(): BelongsTo
    {
        return $this->belongsTo(Record::class);
    }

    /** @return BelongsTo<RecordValue, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(RecordValue::class, 'parent_id');
    }

    /** @return HasMany<RecordValue, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(RecordValue::class, 'parent_id')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    /**
     * همه‌ی فرزندان به صورت بازگشتی
     *
     * @return HasMany<RecordValue, $this>
     */
    public function descendants(): HasMany
    {
        return $this->children()->with('descendants');
    }

    /**
     * شناسه‌ی کوتاه نمایشی و پایدار برای هر record_value.
     * نمونه: hw3...yuof
     */
    public static function shortHashForId(int|string $id): string
    {
        $hash = hash('sha256', 'kada-record-value:'.$id);
        $first = substr(base_convert(substr($hash, 0, 12), 16, 36), 0, 3);
        $last = substr(base_convert(substr($hash, -12), 16, 36), -4);

        return $first.'...'.$last;
    }

    public function shortHash(): string
    {
        return static::shortHashForId($this->id);
    }

    public function identity(): string
    {
        return 'rv-'.$this->id;
    }

    // ---------- مقدار ----------

    /**
     * مقدار typed بر اساس value_type
     */
    public function typedValue(): mixed
    {
        return match ($this->value_type) {
            'integer' => $this->value_number !== null ? (int) $this->value_number : null,
            'decimal', 'formula' => $this->value_number,
            'date', 'datetime' => $this->value_date,
            'boolean' => $this->value_boolean,
            'text', 'json' => $this->value_text,
            'relation' => $this->value_string !== null ? (int) $this->value_string : null,
            default => $this->value_string,
        };
    }

    /**
     * به‌روزرسانی مقدار (تشخیص نوع خودکار یا صریح)
     */
    public function updateValue(mixed $value, string $type = 'auto', ?string $result = null): void
    {
        if ($value === null || $value === '' || $value === []) {
            $this->fill([
                'value_type' => $type === 'auto' ? ($this->value_type ?? 'string') : $type,
                'value_string' => null,
                'value_text' => null,
                'value_number' => null,
                'value_date' => null,
                'value_boolean' => null,
                'attachment_token' => null,
            ])->save();

            return;
        }

        $resolvedType = $type !== 'auto' ? $type : $this->detectType($value);

        $row = [
            'value_type' => $resolvedType,
            'value_string' => null,
            'value_text' => null,
            'value_number' => null,
            'value_date' => null,
            'value_boolean' => null,
            'attachment_token' => null,
        ];

        switch ($resolvedType) {
            case 'integer':
            case 'decimal':
                $row['value_number'] = RecordFields::normalize($value, $resolvedType);
                break;

            case 'formula':
                $row['value_text'] = (string) $value;
                $row['value_number'] = $result ?? (new RecordFormula)->evaluate($row['value_text'], $this->record->numericFields());
                break;

            case 'attachment':
                if (! Str::isUuid($this->attachment_token)) {
                    throw new InvalidArgumentException('پیوست فقط از طریق بارگذاری فایل قابل ثبت است.');
                }
                $row['value_string'] = (string) $value;
                $row['attachment_token'] = $this->attachment_token;
                break;

            case 'date':
            case 'datetime':
                $row['value_date'] = $this->plugin_slug ? $value : RecordFields::normalize($value, $resolvedType);
                break;

            case 'boolean':
                $row['value_boolean'] = RecordFields::normalize($value, 'boolean');
                break;

            case 'text':
            case 'json':
                $row['value_text'] = is_string($value) ? $value : json_encode($value, JSON_THROW_ON_ERROR);
                break;

            case 'relation':
                $row['value_string'] = (string) $value;
                break;

            default: // string
                $str = is_array($value) ? json_encode($value, JSON_THROW_ON_ERROR) : (string) $value;

                if (mb_strlen($str) > 255) {
                    $row['value_text'] = $str;
                    $row['value_type'] = 'text';
                } else {
                    $row['value_string'] = $str;
                }
                break;
        }

        $this->fill($row)->save();
    }

    // ---------- درخت ----------

    /**
     * آیا برگ است؟ (فرزند ندارد)
     */
    public function isLeaf(): bool
    {
        return $this->children()->count() === 0;
    }

    /**
     * آیا ریشه است؟ (والد ندارد)
     */
    public function isRoot(): bool
    {
        return $this->parent_id === null;
    }

    /**
     * مسیر کامل از ریشه تا این گره
     * مثال: "name.prefix_name"
     */
    public function fullPath(string $separator = '.'): string
    {
        $parts = [$this->key];
        $current = $this;

        while ($current->parent_id !== null) {
            $current = $current->parent()->first();
            if (! $current) {
                break;
            }
            array_unshift($parts, $current->key);
        }

        return implode($separator, $parts);
    }

    /**
     * عمق گره در درخت (ریشه = 0)
     */
    public function depth(): int
    {
        $depth = 0;
        $current = $this;

        while ($current->parent_id !== null) {
            $current = $current->parent()->first();
            if (! $current) {
                break;
            }
            $depth++;
        }

        return $depth;
    }

    /**
     * خروجی آرایه‌ای تودرتو
     *
     * @return array<string, mixed>
     */
    public function toArrayTree(): array
    {
        $children = $this->relationLoaded('children')
            ? $this->children
            : $this->children()->get();

        return [
            'id' => $this->id,
            'key' => $this->key,
            'label' => $this->label,
            'kind' => $this->kind,
            'type' => $this->value_type,
            'value' => $this->typedValue(),
            'children' => $children->map(fn ($child) => $child->toArrayTree())->all(),
        ];
    }

    /**
     * همه‌ی برگ‌ها با مسیر کامل
     * مثال: ['name' => 'رضا', 'name.prefix_name' => 'دکتر']
     *
     * @return array<string, mixed>
     */
    public function flattenTree(): array
    {
        $result = [];

        $this->walk(function (RecordValue $node, string $path) use (&$result) {
            if ($node->children->isEmpty()) {
                $result[$path] = $node->typedValue();
            }
        });

        return $result;
    }

    protected function walk(callable $callback, string $prefix = ''): void
    {
        $path = $prefix === '' ? $this->key : $prefix.'.'.$this->key;

        if (! $this->relationLoaded('children')) {
            $this->load('children');
        }

        $callback($this, $path);

        foreach ($this->children as $child) {
            $child->walk($callback, $path);
        }
    }

    // ---------- internal ----------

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
}
