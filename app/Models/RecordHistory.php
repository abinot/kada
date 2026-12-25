<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $record_id
 * @property int|null $user_id
 * @property string|null $user_name
 * @property string $action
 * @property array<string, mixed>|null $changes
 * @property Carbon|null $created_at
 */
class RecordHistory extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'record_id',
        'user_id',
        'user_name',
        'action',
        'changes',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'changes' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function record(): BelongsTo
    {
        return $this->belongsTo(Record::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function changeLabel(string $key): string
    {
        return match (true) {
            $key === 'title' => 'عنوان',
            $key === 'note' => 'یادداشت',
            str_starts_with($key, 'data.') => 'مقدار '.mb_substr($key, 5),
            default => $key,
        };
    }

    public function formatChangeValue(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        if (is_bool($value)) {
            return $value ? 'بله' : 'خیر';
        }

        if (is_array($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE) ?: '—';
        }

        return (string) $value;
    }

    public function actionLabel(): string
    {
        return match ($this->action) {
            'created' => 'ایجاد رکورد',
            'updated' => 'ویرایش رکورد',
            'bulk_updated' => 'ویرایش گروهی',
            'imported' => 'ورود از فایل',
            'restored' => 'بازیابی رکورد',
            'deleted' => 'حذف رکورد',
            'framework_applied' => 'اعمال چهارچوب',
            default => $this->action,
        };
    }
}
