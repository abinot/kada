<?php

namespace App\Models;

use Database\Factories\ImportBatchFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use InvalidArgumentException;

class ImportBatch extends Model
{
    /** @use HasFactory<ImportBatchFactory> */
    use HasFactory, HasUuids;

    protected $fillable = [
        'team_id',
        'project_id',
        'operation',
        'user_id',
        'original_filename',
        'format',
        'record_count',
        'file_size',
        'status',
        'error_message',
        'metadata',
        'reverted_at',
        'reverted_by',
    ];

    protected $casts = [
        'metadata' => 'array',
        'reverted_at' => 'datetime',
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

    /** @return BelongsTo<Team, $this> */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function reverter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reverted_by');
    }

    /** @return HasMany<Record, $this> */
    public function records(): HasMany
    {
        return $this->hasMany(Record::class, 'import_batch_id');
    }

    public function privatePath(): string
    {
        if (! Str::isUuid($this->uuid) || ! in_array($this->operation, ['import', 'export'], true)) {
            throw new InvalidArgumentException('شناسهٔ انتقال معتبر نیست.');
        }

        return 'record-transfers/'.$this->operation.'/'.$this->uuid;
    }

    public function isDownloadable(): bool
    {
        return $this->operation === 'export' && $this->status === 'completed'
            && $this->updated_at->gt(now()->subDay());
    }
}
