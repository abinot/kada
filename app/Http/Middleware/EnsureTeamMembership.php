<?php

namespace App\Http\Middleware;

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTeamMembership
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, ?string $minimumRole = null): Response
    {
        $user = $request->user();
        $team = $this->team($request);
        $hasTeamRouteParameter = ($request->route('current_team') ?? $request->route('team')) !== null;

        abort_if(! $user, 403);

        if ($hasTeamRouteParameter) {
            abort_if(! $team || ! $user->belongsToTeam($team), 403);
        }

        $this->ensureTeamMemberHasRequiredRole($user, $team, $minimumRole);

        return $next($request);
    }

    /**
     * Ensure the given user has at least the given role, if applicable.
     */
    protected function ensureTeamMemberHasRequiredRole(User $user, ?Team $team, ?string $minimumRole): void
    {
        if ($minimumRole === null) {
            return;
        }

        abort_if(! $team, 403);

        $role = $user->teamRole($team);

        $requiredRole = TeamRole::tryFrom($minimumRole);

        abort_if(
            $requiredRole === null ||
            $role === null ||
            ! $role->isAtLeast($requiredRole),
            403,
        );
    }

    /**
     * Get the team associated with the request.
     */
    protected function team(Request $request): ?Team
    {
        $team = $request->route('current_team') ?? $request->route('team');

        if (is_string($team)) {
            $team = Team::where('uuid', $team)->first();
        }

        return $team;
    }
}
