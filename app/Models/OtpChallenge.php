<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $phone
 * @property string $purpose
 * @property string $code_hash
 * @property string|null $name
 * @property array<string, mixed>|null $payload
 * @property int $attempts
 * @property Carbon|null $expires_at
 * @property Carbon|null $consumed_at
 */
class OtpChallenge extends Model
{
    protected $fillable = [
        'phone',
        'purpose',
        'code_hash',
        'name',
        'payload',
        'attempts',
        'expires_at',
        'consumed_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
        ];
    }
}
