<?php

namespace App\Support;

use App\Models\Project;
use App\Models\Team;
use App\Models\User;

class TeamContext
{
    /**
     * Resolve the workspace/team for the current request or a given project.
     *
     * Route-bound workspaces win, except that a project must belong to the
     * resolved workspace. When no workspace is present in the URL (direct
     * Livewire tests and legacy links), the project's workspace is used so we
     * never depend on a "current team" being switched globally.
     */
    public static function resolve(?Project $project = null, ?User $user = null): ?Team
    {
        $user ??= auth()->user();
        $route = request()->route();

        $routeTeam = $route?->parameter('current_team') ?? $route?->parameter('team');

        if ($routeTeam instanceof Team) {
            $team = Team::query()->find($routeTeam->id);
        } elseif (is_string($routeTeam) && $routeTeam !== '') {
            $team = Team::query()->where('uuid', $routeTeam)->first();
        } else {
            $team = null;
        }

        if ($team) {
            abort_if(! $user || ! $user->belongsToTeam($team), 403);

            if ($project && $project->team_id !== $team->id) {
                abort(404);
            }

            abort_if($project && ! $user->can('view', $project), 403);

            return $team;
        }

        if ($project) {
            $team = $project->team;

            abort_if(! $team || ! $user || ! $user->can('view', $project), 403);

            return $team;
        }

        if ($user) {
            $current = $user->currentTeam;

            if ($current && $user->belongsToTeam($current)) {
                return $current;
            }

            $personal = $user->personalTeam();

            if ($personal && $user->belongsToTeam($personal)) {
                return $personal;
            }

            return $user->teams()->orderBy('teams.name')->first();
        }

        return null;
    }
}
