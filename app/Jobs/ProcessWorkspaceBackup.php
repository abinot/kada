<?php

namespace App\Jobs;

use App\Models\Team;
use App\Models\User;
use App\Services\Backups\WorkspaceArchive;
use App\Services\Backups\WorkspaceBackups;
use App\Services\Backups\WorkspaceExporter;
use App\Services\Backups\WorkspaceRestorer;
use App\Services\ErrorMonitor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ProcessWorkspaceBackup implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public int $timeout;

    public function __construct(public readonly string $uuid, public readonly ?string $source = null)
    {
        $this->timeout = max(1, (int) config('operations.backups.timeout'));
    }

    public function handle(WorkspaceBackups $backups, WorkspaceArchive $archive, WorkspaceExporter $exporter, WorkspaceRestorer $restorer): void
    {
        $query = DB::table('workspace_backups')->where('uuid', $this->uuid);
        if (! (clone $query)->where('status', 'queued')->update(['status' => 'running', 'updated_at' => now()])) {
            return;
        }

        try {
            $restored = DB::transaction(function () use ($backups, $archive, $exporter, $restorer, $query): bool {
                // SQLite ignores FOR UPDATE. Start with a write to avoid upgrading a read lock while the web request saves its session.
                if (DB::getDriverName() === 'sqlite') {
                    (clone $query)->where('status', 'running')->update(['updated_at' => now()]);
                }
                $operation = (clone $query)->where('status', 'running')->where('expires_at', '>', now())->lockForUpdate()->firstOrFail();
                $team = Team::query()->whereKey($operation->team_id)->lockForUpdate()->firstOrFail();
                $owner = User::query()->whereKey($operation->user_id)->firstOrFail();
                $team->memberships()->where('user_id', $owner->id)->lockForUpdate()->firstOrFail();
                $backups->authorize($team, $owner);

                if ($operation->operation === 'export') {
                    $result = ['bytes' => $archive->write($this->uuid, $team, $owner, $exporter->rows($team, $owner))];
                } else {
                    $source = $this->source ? $backups->export($team, $owner, $this->source)->uuid : $this->uuid;
                    $copy = $restorer->restore($team, $owner, $archive->read($source, $team, $owner));
                    $result = ['restored_team_id' => $copy->id];
                }

                $query->update($result + ['status' => 'completed', 'updated_at' => now()]);

                return $operation->operation === 'restore';
            });
        } catch (Throwable $error) {
            $restorer->rollbackFiles();
            $backups->failed($this->uuid);
            ErrorMonitor::report($error);
            Log::error('Workspace backup failed', [
                'operation' => $this->uuid,
                'error' => $error::class,
                'code' => $error->getCode(),
                'driver_code' => $error instanceof QueryException ? ($error->errorInfo[1] ?? null) : null,
                'location' => basename($error->getFile()).':'.$error->getLine(),
            ]);

            return;
        }

        if ($restored && $this->source === null) {
            Storage::disk('local')->delete(WorkspaceArchive::path($this->uuid));
        }
    }

    public function failed(?Throwable $exception): void
    {
        app(WorkspaceBackups::class)->failed($this->uuid);
    }
}
