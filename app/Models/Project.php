<?php

namespace App\Models;

use Database\Factories\ProjectFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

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
        'protect_manager_records',
    ];

    protected $casts = [
        'settings' => 'array',
        'protect_manager_records' => 'boolean',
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

    /** @return BelongsTo<Team, $this> */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * رکوردهای این پروژه (چند-به-چند)
     *
     * @return BelongsToMany<Record, $this>
     */
    public function records(): BelongsToMany
    {
        return $this->belongsToMany(Record::class, 'project_record')
            ->withPivot(['added_by', 'is_active'])
            ->withTimestamps();
    }

    /**
     * فقط رکوردهای فعال این پروژه
     *
     * @return BelongsToMany<Record, $this>
     */
    public function activeRecords(): BelongsToMany
    {
        return $this->records()->wherePivot('is_active', true);
    }

    public function recordViewsFor(User $user): Builder
    {
        return DB::table('record_views')->where('project_id', $this->id)
            ->where(fn (Builder $query) => $query->where('user_id', $user->id)->orWhere('shared', true));
    }

    /**
     * @param  iterable<RecordValue>  $values
     * @return Collection<int, Record>
     */
    public function relatedRecords(iterable $values): Collection
    {
        $ids = collect($values)->where('value_type', 'relation')->pluck('value_string')->filter()->unique();

        return $ids->isEmpty() ? collect() : $this->activeRecords()->whereIn('records.id', $ids)
            ->get(['records.id', 'records.uuid', 'records.title'])->keyBy('id');
    }

    private function coreFields(): Builder
    {
        return DB::table('project_record as link')
            ->join('records as r', 'r.id', '=', 'link.record_id')
            ->join('record_values as rv', 'rv.record_id', '=', 'r.id')
            ->where('link.project_id', $this->id)->where('link.is_active', true)
            ->whereNull('r.deleted_at')->whereNull('rv.plugin_slug');
    }

    // ---------- متدهای کمکی ----------

    /**
     * همه‌ی کلیدهای استفاده‌شده در این پروژه
     * (برای پیشنهاد key هنگام ساخت رکورد جدید)
     *
     * @return list<string>
     */
    public function usedKeys(): array
    {
        return array_values($this->coreFields()
            ->distinct()
            ->orderBy('rv.key')
            ->pluck('rv.key')
            ->all());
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
        $key = DB::connection()->getDriverName() === 'mysql' ? 'BINARY rv.key' : 'rv.key';
        $ranked = $this->coreFields()->whereNull('rv.parent_id')->select('rv.id')
            ->selectRaw("{$key} as field_key, ROW_NUMBER() OVER (PARTITION BY rv.record_id, {$key} ORDER BY rv.sort_order, rv.id) - 1 AS occurrence");

        return DB::query()->fromSub($ranked, 'ranked')->select('field_key', 'occurrence')
            ->selectRaw('MIN(id) AS first_id, COUNT(*) AS frequency')
            ->groupBy('field_key', 'occurrence')->orderByDesc('frequency')->orderBy('field_key')->orderBy('occurrence')
            ->limit(max(1, $limit))->get()->map(static fn (object $row): array => [
                'id' => 'rv-'.$row->first_id,
                'key' => (string) $row->field_key,
                'occurrence' => (int) $row->occurrence,
                'record_value_id' => (int) $row->first_id,
                'short' => RecordValue::shortHashForId($row->first_id),
                'count' => (int) $row->frequency,
            ])->all();
    }

    /**
     * پرتکرارترین کلیدها در این پروژه
     * خروجی: ['name' => 47, 'phone' => 25, ...]
     *
     * @return array<string, int>
     */
    public function keyFrequency(int $limit = 20): array
    {
        return $this->coreFields()
            ->select('rv.key')->selectRaw('COUNT(*) as count')
            ->groupBy('rv.key')
            ->orderByDesc('count')->orderBy('rv.key')
            ->limit($limit)
            ->pluck('count', 'key')
            ->all();
    }
}
