<?php

namespace App\Services;

use App\Models\Membership;
use App\Models\Project;
use App\Models\Record;
use App\Models\User;
use App\Policies\ProjectPolicy;
use Illuminate\Support\Collection;

/**
 * Per-operation input for the normal project policy. Memberships are fetched once
 * and the policy's record checks use ProjectAccess's existing bulk query. Never
 * retain this snapshot across requests, queue jobs, or delivery attempts.
 */
final class NotificationAccess extends ProjectAccess
{
    /** @var Collection<string, Membership> */
    private Collection $memberships;

    /** @var array<string, array<int, array{edit: bool, delete: bool}>> */
    private array $recordPermissions = [];

    /**
     * @param  list<int>  $userIds
     * @param  list<int>  $teamIds
     * @param  list<Record>  $batch
     */
    private function __construct(array $userIds, array $teamIds, private readonly array $batch)
    {
        $this->memberships = Membership::query()->whereHas('team')
            ->whereIn('user_id', array_unique($userIds))->whereIn('team_id', array_unique($teamIds))
            ->get()->keyBy(fn (Membership $member): string => $member->user_id.':'.$member->team_id);
    }

    /**
     * @param  list<int>  $userIds
     * @param  list<int>  $teamIds
     * @param  list<Record>  $batch
     */
    public static function policy(array $userIds, array $teamIds, array $batch = []): ProjectPolicy
    {
        return new ProjectPolicy(new self($userIds, $teamIds, $batch));
    }

    public function membership(User $user, int $teamId): ?Membership
    {
        return $this->memberships->get($user->id.':'.$teamId);
    }

    public function recordRights(User $user, Project $project, iterable $records): array
    {
        $key = $user->id.':'.$project->id;
        $this->recordPermissions[$key] ??= parent::recordRights($user, $project, $this->batch);

        return array_intersect_key($this->recordPermissions[$key], collect($records)->keyBy('id')->all());
    }
}
