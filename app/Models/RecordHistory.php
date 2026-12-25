<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Plugins\Framework\FrameworkService;

/**
 * @property int $id
 * @property int $record_id
 * @property int|null $user_id
 * @property string|null $user_name
 * @property string $action
 * @property array<string, mixed>|null $changes
 * @property array<string, mixed>|null $snapshot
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
        'snapshot',
        'created_at',
    ];

    protected $hidden = ['snapshot'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'changes' => 'array',
            'snapshot' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Record, $this> */
    public function record(): BelongsTo
    {
        return $this->belongsTo(Record::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, array<string, mixed>>
     */
    public static function indexedRows(array $rows): array
    {
        $paths = [];
        $counts = [];
        $indexed = [];
        foreach ($rows as $index => $row) {
            $prefix = isset($row['parent']) ? $paths[$row['parent']].'.' : '';
            $path = $prefix.addcslashes($row['key'], '\\.#');
            $occurrence = $counts[$path] = ($counts[$path] ?? 0) + 1;
            $path .= $occurrence > 1 ? '#'.$occurrence : '';
            $paths[$index] = $path;
            $indexed[$path] = $row;
        }

        return $indexed;
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array<string, array{old: mixed, new: mixed}>
     */
    public static function diff(array $before, array $after): array
    {
        $changes = [];
        foreach (['title', 'note'] as $key) {
            $old = $before[$key] ?? null;
            $new = $after[$key] ?? null;
            if ($old !== $new) {
                $changes[$key] = compact('old', 'new');
            }
        }
        $oldRows = self::indexedRows($before['rows'] ?? []);
        $newRows = self::indexedRows($after['rows'] ?? []);
        foreach (array_keys($oldRows + $newRows) as $path) {
            $left = $oldRows[$path] ?? null;
            $right = $newRows[$path] ?? null;
            $old = $left['value'] ?? null;
            $new = $right['value'] ?? null;
            if (! $left || ! $right || $old !== $new || ($left['token'] ?? null) !== ($right['token'] ?? null)) {
                $changes['data.'.$path] = compact('old', 'new');
                if ($old === $new && $left && $right) {
                    $changes['attachment.'.$path] = ['old' => 'فایل قبلی', 'new' => 'فایل جدید'];
                }
            }
            if ($left && $right) {
                foreach (['type', 'result', 'label', 'kind', 'sort_order'] as $field) {
                    $old = $left[$field] ?? null;
                    $new = $right[$field] ?? null;
                    if ($old !== $new) {
                        $changes[$field.'.'.$path] = compact('old', 'new');
                    }
                }
            }
        }

        return $changes;
    }

    public function restoreVersion(Project $project, Record $record, User $user): void
    {
        abort_unless($user->can('view', $project), 403);
        abort_unless($this->record_id === $record->id && isset($this->snapshot['rows']), 404);
        DB::transaction(function () use ($project, $record, $user): void {
            $current = $project->activeRecords()->whereKey($record->id)->lockForUpdate()->firstOrFail();
            abort_unless($user->can('updateRecord', [$project, $current]), 403);
            abort_if(app(FrameworkService::class)->hasAppliedTemplate($current), 403);
            $before = $current->historySnapshot();
            $snapshot = $this->snapshot;
            if (self::diff($before, $snapshot) === []) {
                return;
            }
            $current->update(['title' => $snapshot['title'], 'note' => $snapshot['note']]);
            $current->values()->delete();
            $ids = [];
            foreach ($snapshot['rows'] as $index => $row) {
                $node = $current->values()->make([
                    'key' => $row['key'], 'parent_id' => isset($row['parent']) ? $ids[$row['parent']] : null,
                    'label' => $row['label'], 'kind' => $row['kind'], 'sort_order' => $row['sort_order'],
                    'attachment_token' => $row['token'] ?? null,
                ]);
                if ($row['type'] === 'attachment' && ! Storage::disk('local')->exists($node->attachmentPath($current))) {
                    throw ValidationException::withMessages(['version' => 'فایل پیوست این نسخه در دسترس نیست.']);
                }
                if ($row['type'] === 'relation' && $row['value'] !== null && ! $project->activeRecords()->whereKey($row['value'])->exists()) {
                    throw ValidationException::withMessages(['version' => 'رکورد مرتبط این نسخه در دسترس نیست.']);
                }
                $node->updateValue($row['value'], $row['type'], $row['result'] ?? null);
                $ids[$index] = $node->id;
            }
            $current->touch();
            $current->logChanges($before, 'version_restored', $user);
        });
        $record->refresh();
    }

    public function changeLabel(string $key): string
    {
        return match (true) {
            $key === 'title' => 'عنوان',
            $key === 'note' => 'یادداشت',
            str_starts_with($key, 'data.') => 'مقدار '.mb_substr($key, 5),
            str_starts_with($key, 'type.') => 'نوع '.mb_substr($key, 5),
            str_starts_with($key, 'result.') => 'نتیجهٔ '.mb_substr($key, 7),
            str_starts_with($key, 'sort_order.') => 'ترتیب '.mb_substr($key, 11),
            str_starts_with($key, 'attachment.') => 'پیوست '.mb_substr($key, 11),
            str_starts_with($key, 'label.') => 'برچسب '.mb_substr($key, 6),
            str_starts_with($key, 'kind.') => 'گروه '.mb_substr($key, 5),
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
            'version_restored' => 'بازیابی نسخهٔ قبلی',
            'baseline' => 'نسخهٔ پیش از ویرایش',
            'deleted' => 'حذف رکورد',
            'framework_applied' => 'اعمال چهارچوب',
            default => $this->action,
        };
    }
}
