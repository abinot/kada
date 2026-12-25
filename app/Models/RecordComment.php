<?php

namespace App\Models;

use Database\Factories\RecordCommentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** @property list<array{uuid: string, name: string}>|null $mentions */
class RecordComment extends Model
{
    /** @use HasFactory<RecordCommentFactory> */
    use HasFactory;

    protected $fillable = ['project_id', 'record_id', 'user_id', 'user_name', 'body', 'mentions'];

    protected function casts(): array
    {
        return ['mentions' => 'array'];
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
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
}
