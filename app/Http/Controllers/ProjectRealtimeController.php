<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Team;
use App\Services\ProjectRealtime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ProjectRealtimeController extends Controller
{
    public function __construct(private readonly ProjectRealtime $realtime) {}

    public function show(Team $currentTeam, Project $project): JsonResponse
    {
        $this->checkProject($currentTeam, $project);

        return response()->json([
            'revision' => DB::table('project_revisions')->where('project_id', $project->id)->value('revision') ?? '0',
            'poll' => max(5, (int) config('operations.realtime.poll_seconds')),
            'socket' => $this->realtime->enabled() ? [
                'url' => $this->realtime->socketUrl(),
                'channel' => $this->realtime->channel($project->uuid),
                'auth' => route('projects.realtime.auth', ['current_team' => $currentTeam, 'project' => $project], false),
            ] : null,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function authorizeSocket(Request $request, Team $currentTeam, Project $project): JsonResponse
    {
        $this->checkProject($currentTeam, $project);
        abort_unless($this->realtime->enabled(), 404);
        $data = $request->validate([
            'socket_id' => ['required', 'string', 'regex:/^\d{1,24}\.\d{1,24}$/D'],
            'channel_name' => ['required', 'string'],
        ]);
        abort_unless($data['channel_name'] === $this->realtime->channel($project->uuid), 403);

        return response()->json(['auth' => $this->realtime->authorize($project->uuid, $data['socket_id'])])
            ->header('Cache-Control', 'private, no-store');
    }

    private function checkProject(Team $team, Project $project): void
    {
        abort_unless($project->team_id === $team->id, 404);
        Gate::authorize('view', $project);
    }
}
