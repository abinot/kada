<?php

namespace App\Services;

use App\Enums\TeamRole;
use App\Models\Membership;
use App\Models\Project;
use App\Models\Record;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class ProjectAccess
{
    public const ABILITIES = [
        'view' => 'مشاهده',
        'create' => 'ثبت رکورد',
        'edit' => 'ویرایش رکورد',
        'delete' => 'حذف رکورد',
        'manage' => 'ویرایش و آرشیو پروژه',
    ];

    public function membership(User $user, int $teamId): ?Membership
    {
        return $user->teamMemberships()->where('team_id', $teamId)->whereHas('team')->first();
    }

    public function canCreateProject(User $user, Team $team): bool
    {
        $membership = $this->membership($user, $team->id);

        return $membership && ($membership->role->isAtLeast(TeamRole::Admin)
            || ($membership->project_access['create_projects'] ?? true));
    }

    public function allows(User $user, Project $project, string $ability): bool
    {
        $membership = $this->membership($user, $project->team_id);

        return $membership && ! $project->trashed() && $this->grants($membership, $project->id, $ability);
    }

    private function grants(Membership $member, int $projectId, string $ability): bool
    {
        return in_array($ability, $this->rightsFor($member, $projectId), true);
    }

    /** @return list<string> */
    public function rightsFor(Membership $member, int $projectId): array
    {
        if ($member->role->isAtLeast(TeamRole::Admin) || $member->project_access === null) {
            return array_keys(self::ABILITIES);
        }

        $access = $member->project_access;
        $rights = $access['projects'][$projectId] ?? $access['default'] ?? [];

        return in_array('view', $rights, true) ? $rights : [];
    }

    /** @return Builder<Project> */
    public function visibleProjects(User $user): Builder
    {
        $openTeams = $allowed = $hidden = [];
        foreach ($user->teamMemberships()->whereHas('team')->get() as $member) {
            if ($member->role->isAtLeast(TeamRole::Admin) || $member->project_access === null) {
                $openTeams[] = $member->team_id;

                continue;
            }

            $access = $member->project_access;
            $open = in_array('view', $access['default'] ?? [], true);
            if ($open) {
                $openTeams[] = $member->team_id;
            }
            foreach ($access['projects'] ?? [] as $id => $rights) {
                if ($open && ! in_array('view', $rights, true)) {
                    $hidden[] = $id;
                } elseif (! $open && in_array('view', $rights, true)) {
                    $allowed[$member->team_id][] = $id;
                }
            }
        }

        return Project::query()->where(function (Builder $query) use ($openTeams, $allowed, $hidden): void {
            $query->whereIn('projects.team_id', $openTeams)->whereNotIn('projects.id', $hidden);
            foreach ($allowed as $teamId => $ids) {
                $query->orWhere(fn (Builder $query) => $query->where('projects.team_id', $teamId)->whereIn('projects.id', $ids));
            }
        });
    }

    /**
     * A shared record has one set of values. Every linked workspace must permit a change.
     * Null editors means unrestricted; an empty list reserves editing for managers.
     *
     * @param  iterable<Record>  $records
     * @return array<int, array{edit: bool, delete: bool}>
     */
    public function recordRights(User $user, Project $project, iterable $records): array
    {
        $records = collect($records)->keyBy('id');
        if ($records->isEmpty()) {
            return [];
        }

        $links = DB::table('project_record as link')
            ->join('projects as p', 'link.project_id', '=', 'p.id')
            ->join('records as r', 'link.record_id', '=', 'r.id')
            ->leftJoin('team_members as author', fn ($join) => $join->on('author.team_id', '=', 'p.team_id')->on('author.user_id', '=', 'r.created_by'))
            ->whereIn('link.record_id', $records->keys())
            ->whereNull('p.deleted_at')
            ->get(['link.record_id', 'link.project_id', 'link.is_active', 'link.editor_memberships', 'p.team_id', 'p.protect_manager_records', 'author.role as author_role']);

        $members = $user->teamMemberships()->whereHas('team')->whereIn('team_id', $links->pluck('team_id')->unique())->get()->keyBy('team_id');
        $rights = [];
        foreach ($links->groupBy('record_id') as $id => $group) {
            if (! $group->contains(fn (object $link): bool => $link->project_id === $project->id && $link->is_active)) {
                continue;
            }
            $rights[$id] = ['edit' => true, 'delete' => true];
            foreach ($group as $link) {
                $member = $members->get($link->team_id);
                if ($member?->role->isAtLeast(TeamRole::Admin)) {
                    continue;
                }
                if (! $member || ($link->protect_manager_records && in_array($link->author_role, ['owner', 'admin'], true))
                    || ($link->editor_memberships !== null && ! in_array($member->id, json_decode($link->editor_memberships, true) ?? [], true))) {
                    $rights[$id] = ['edit' => false, 'delete' => false];

                    break;
                }
                foreach (['edit', 'delete'] as $ability) {
                    $rights[$id][$ability] = $rights[$id][$ability] && $this->grants($member, $link->project_id, $ability);
                }
            }
        }

        return $rights;
    }
}
