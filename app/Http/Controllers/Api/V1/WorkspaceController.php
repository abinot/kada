<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ApiKey;
use App\Models\Project;
use App\Models\Team;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WorkspaceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        /** @var ApiKey $key */
        $key = $request->attributes->get('api_key');
        $teams = $request->user()->visibleWorkspaces()->map(function (Team $team) use ($key): ?array {
            $projects = $team->projects->filter($key->coversProject(...))->values();
            if (! $key->coversTeam($team->id) && $projects->isEmpty()) {
                return null;
            }

            return [
                'uuid' => $team->uuid,
                'name' => $team->name,
                'projects' => $projects->map(fn (Project $project): array => [
                    'uuid' => $project->uuid,
                    'name' => $project->name,
                    'records_url' => route('api.v1.projects.records.index', $project),
                ]),
            ];
        })->filter()->values();

        return response()->json(['data' => $teams, 'read_only' => $key->read_only]);
    }
}
