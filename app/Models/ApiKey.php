<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\ApiKeyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property array{all: bool, teams: list<int>, projects: list<int>} $scope
 * @property bool $read_only
 * @property CarbonImmutable|null $last_used_at
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $revoked_at
 */
#[Fillable(['name', 'prefix', 'token_hash', 'scope', 'read_only', 'expires_at'])]
#[Hidden(['token_hash'])]
class ApiKey extends Model
{
    /** @use HasFactory<ApiKeyFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'scope' => 'array',
            'read_only' => 'boolean',
            'last_used_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @param array{all: bool, teams: list<int>, projects: list<int>} $scope */
    public static function issue(User $user, string $name, array $scope, bool $readOnly = false, ?\DateTimeInterface $expires = null): string
    {
        $token = 'kada_'.bin2hex(random_bytes(32));
        $user->apiKeys()->create([
            'name' => $name,
            'prefix' => substr($token, 0, 13),
            'token_hash' => hash('sha256', $token),
            'scope' => $scope,
            'read_only' => $readOnly,
            'expires_at' => $expires,
        ]);

        return $token;
    }

    public function coversTeam(int $teamId): bool
    {
        return ($this->scope['all'] ?? false) === true || in_array($teamId, $this->scope['teams'] ?? [], true);
    }

    public function coversProject(Project $project): bool
    {
        return $this->coversTeam($project->team_id) || in_array($project->id, $this->scope['projects'] ?? [], true);
    }
}
