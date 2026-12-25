<?php

namespace App\Policies;

use App\Enums\TeamRole;
use App\Models\Project;
use App\Models\Record;
use App\Models\Team;
use App\Models\User;
use App\Services\ProjectAccess;

class ProjectPolicy
{
    public function __construct(private ProjectAccess $access) {}

    public function create(User $user, Team $team): bool
    {
        return $this->access->canCreateProject($user, $team);
    }

    public function view(User $user, Project $project): bool
    {
        return $this->access->allows($user, $project, 'view');
    }

    public function update(User $user, Project $project): bool
    {
        return $this->access->allows($user, $project, 'manage');
    }

    public function delete(User $user, Project $project): bool
    {
        return $this->update($user, $project);
    }

    public function protectRecords(User $user, Project $project): bool
    {
        return $this->access->membership($user, $project->team_id)?->role->isAtLeast(TeamRole::Admin) ?? false;
    }

    public function createRecord(User $user, Project $project): bool
    {
        return $this->access->allows($user, $project, 'create');
    }

    public function updateRecord(User $user, Project $project, Record $record): bool
    {
        return $this->access->recordRights($user, $project, [$record])[$record->id]['edit'] ?? false;
    }

    public function deleteRecord(User $user, Project $project, Record $record): bool
    {
        return $this->access->recordRights($user, $project, [$record])[$record->id]['delete'] ?? false;
    }
}
