<?php

namespace App\Http\Middleware;

use App\Models\ApiKey;
use App\Models\Project;
use App\Models\Record;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateApiKey
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();
        $key = $token ? ApiKey::query()->with('user')
            ->where('token_hash', hash('sha256', $token))
            ->whereNull('revoked_at')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->first() : null;

        if (! $key?->user) {
            return response()->json(['message' => 'کلید معتبر نیست یا منقضی شده است.'], 401, ['WWW-Authenticate' => 'Bearer']);
        }

        Auth::setUser($key->user);
        $request->attributes->set('api_key', $key);
        $project = $request->route('project');
        $record = $request->route('record');
        if ($project !== null) {
            abort_unless($project instanceof Project && $key->coversProject($project) && $key->user->can('view', $project), 404);
        }
        if ($record !== null) {
            abort_unless($record instanceof Record && $project->activeRecords()->whereKey($record->id)->exists(), 404);
        }
        if (! $request->isMethodSafe()) {
            abort_if($key->read_only, 403);
            if ($record) {
                abort_unless($record->projects()->get(['projects.id', 'projects.team_id'])->every($key->coversProject(...)), 403);
            }
        }

        if (! $key->last_used_at || $key->last_used_at->lt(now()->subMinute())) {
            $key->last_used_at = now();
            $key->save();
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
