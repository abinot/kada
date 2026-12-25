<?php

namespace App\Core\Plugins;

use App\Enums\PluginScope;
use App\Models\PluginActivation;
use App\Models\Project;
use App\Models\Record;
use App\Models\Team;
use App\Models\User;

final class PluginAccess
{
    public function __construct(private readonly PluginManager $manager) {}

    /** @param list<string> $permissions */
    public function forTeam(string $slug, Team $team, ?User $user, array $permissions): ?PluginActivation
    {
        $activation = $this->manager->activationFor($slug, PluginScope::Team, $team->id);
        if (! $activation || $team->trashed() || $activation->scope_type !== PluginScope::Team || $activation->scope_id !== $team->id
            || array_diff($permissions, $activation->permissions ?? []) !== [] || ! $user?->belongsToTeam($team)) {
            return null;
        }

        return $activation;
    }

    /** @param list<string> $permissions */
    public function forProject(string $slug, Project $project, ?User $user, array $permissions): ?PluginActivation
    {
        if (! $project->team || $project->trashed()) {
            return null;
        }

        $activation = $this->forTeam($slug, $project->team, $user, $permissions);

        return $activation && $user?->can('view', $project) ? $activation : null;
    }

    /** Histories do not identify the source project, so never broadcast a shared record. */
    public function source(Record $record): ?Project
    {
        $projects = $record->projects()->with('team')->limit(2)->get();
        if ($projects->count() !== 1 || ! $projects->first()->getRelation('pivot')->is_active) {
            return null;
        }

        return $projects->first();
    }
}
