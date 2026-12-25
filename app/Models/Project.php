<?php

namespace App\Models;

use Database\Factories\ProjectFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Project extends Model
{
    /** @use HasFactory<ProjectFactory> */
    use HasFactory, HasUuids, SoftDeletes;

    protected $fillable = [
        'team_id',
        'uuid',
        'name',
        'description',
        'settings',
    ];

    protected $casts = [
        'settings' => 'array',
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

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * رکوردهای این پروژه (چند-به-چند)
     */
    public function records(): BelongsToMany
    {
        return $this->belongsToMany(Record::class, 'project_record')
            ->withPivot(['added_by', 'is_active'])
            ->withTimestamps();
    }

    /**
     * فقط رکوردهای فعال این پروژه
     */
    public function activeRecords(): BelongsToMany
    {
        return $this->records()->wherePivot('is_active', true);
    }

    // ---------- متدهای کمکی ----------

    /**
     * همه‌ی کلیدهای استفاده‌شده در این پروژه
     * (برای پیشنهاد key هنگام ساخت رکورد جدید)
     */
    public function usedKeys(): array
    {
        return RecordValue::query()
            ->core()
            ->whereHas('record', function ($q) {
                $q->whereHas('projects', fn ($q) => $q->where('projects.id', $this->id));
            })
            ->distinct()
            ->orderBy('key')
            ->pluck('key')
            ->all();
    }

    /**
     * تعریف ستون‌ها بر اساس هویت واقعی record_value (نه فقط نام کلید).
     *
     * هر مقدار ریشه‌ی مستقل با همان کلید، یک ستون جدا با شناسه‌ی پایدار
     * «rv-{record_value_id}» است تا مقادیر تکراری از دست نروند.
     *
     * @return array<int, array{id: string, key: string, occurrence: int, record_value_id: int, short: string, count: int}>
     */
    public function columnDefinitions(int $limit = 500): array
    {
        $rows = RecordValue::query()
            ->core()
            ->whereNull('parent_id')
            ->whereHas('record', function ($q) {
                $q->whereHas('projects', fn ($q) => $q->where('projects.id', $this->id));
            })
            ->orderBy('record_id')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'record_id', 'key', 'sort_order']);

        $occurrences = [];
        $columns = [];

        foreach ($rows as $row) {
            $recordId = (int) $row->record_id;
            $key = (string) $row->key;
            $occurrence = $occurrences[$recordId][$key] ?? 0;
            $occurrences[$recordId][$key] = $occurrence + 1;

            $signature = $key."\0".$occurrence;

            if (! isset($columns[$signature])) {
                $columns[$signature] = [
                    'id' => 'rv-'.$row->id,
                    'key' => $key,
                    'occurrence' => $occurrence,
                    'record_value_id' => (int) $row->id,
                    'short' => RecordValue::shortHashForId($row->id),
                    'count' => 0,
                ];
            } else {
                // شناسه‌ی ستون باید به کوچک‌ترین/اولین مقدار واقعی اشاره کند
                if ((int) $row->id < $columns[$signature]['record_value_id']) {
                    $columns[$signature]['record_value_id'] = (int) $row->id;
                    $columns[$signature]['id'] = 'rv-'.$row->id;
                    $columns[$signature]['short'] = RecordValue::shortHashForId($row->id);
                }
            }

            $columns[$signature]['count']++;
        }

        $columns = array_values($columns);

        usort($columns, function (array $a, array $b): int {
            $byCount = $b['count'] <=> $a['count'];

            if ($byCount !== 0) {
                return $byCount;
            }

            $byKey = strcmp($a['key'], $b['key']);

            return $byKey !== 0 ? $byKey : ($a['occurrence'] <=> $b['occurrence']);
        });

        return array_slice($columns, 0, max(1, $limit));
    }

    /**
     * پرتکرارترین کلیدها در این پروژه    /**
     * پرتکرارترین کلیدها در این پروژه
     * خروجی: ['name' => 47, 'phone' => 25, ...]
     */
    public function keyFrequency(int $limit = 20): array
    {
        return RecordValue::query()
            ->core()
            ->whereHas('record', function ($q) {
                $q->whereHas('projects', fn ($q) => $q->where('projects.id', $this->id));
            })
            ->selectRaw('`key`, COUNT(*) as count')
            ->groupBy('key')
            ->orderByDesc('count')
            ->limit($limit)
            ->pluck('count', 'key')
            ->all();
    }
}
