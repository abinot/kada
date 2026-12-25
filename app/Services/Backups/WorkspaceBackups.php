<?php

namespace App\Services\Backups;

use App\Jobs\ProcessWorkspaceBackup;
use App\Models\Team;
use App\Models\User;
use App\Services\ErrorMonitor;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use stdClass;
use Throwable;

class WorkspaceBackups
{
    public function authorize(Team $team, User $owner): void
    {
        abort_unless($owner->ownsTeam($team), 403);
        foreach ($team->projects()->lazyById(100) as $project) {
            abort_unless($owner->can('view', $project), 403);
        }
    }

    public function available(Team $team, User $owner): Builder
    {
        return DB::table('workspace_backups')
            ->where('team_id', $team->id)->where('user_id', $owner->id)
            ->where('expires_at', '>', now());
    }

    public function export(Team $team, User $owner, string $uuid): stdClass
    {
        return $this->available($team, $owner)->where('uuid', $uuid)
            ->where('operation', 'export')->where('status', 'completed')->firstOrFail();
    }

    public function submit(Team $team, User $owner, ?UploadedFile $archive = null, ?string $source = null): void
    {
        $this->authorize($team, $owner);
        $export = $source ? $this->export($team, $owner, $source) : null;
        $uuid = (string) Str::uuid7();
        $path = WorkspaceArchive::path($uuid);

        try {
            if ($archive !== null) {
                throw_unless(Storage::disk('local')->putFileAs(dirname($path), $archive, basename($path), 'private'), RuntimeException::class);
            }
            DB::table('workspace_backups')->insert([
                'uuid' => $uuid, 'team_id' => $team->id, 'user_id' => $owner->id,
                'operation' => $archive || $export ? 'restore' : 'export', 'bytes' => $archive?->getSize() ?? $export?->bytes,
                'expires_at' => now()->addHours(max(1, (int) config('operations.backups.retention_hours'))),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            ProcessWorkspaceBackup::dispatch($uuid, $source)->afterCommit();
        } catch (Throwable $error) {
            Storage::disk('local')->delete($path);
            $this->failed($uuid);
            ErrorMonitor::report($error);
            throw ValidationException::withMessages(['archive' => 'ثبت درخواست ناموفق بود. دوباره تلاش کنید.']);
        }
    }

    public function failed(string $uuid): void
    {
        if (DB::table('workspace_backups')->where('uuid', $uuid)->whereIn('status', ['queued', 'running'])
            ->update(['status' => 'failed', 'updated_at' => now()])) {
            Storage::disk('local')->delete(WorkspaceArchive::path($uuid));
        }
    }

    public function remove(string $uuid): bool
    {
        if (! Storage::disk('local')->delete(WorkspaceArchive::path($uuid))) {
            return false;
        }

        return DB::table('workspace_backups')->where('uuid', $uuid)->delete() > 0;
    }
}
