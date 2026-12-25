<?php

namespace App\Console\Commands;

use App\Services\Backups\WorkspaceBackups;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

#[Signature('kada:backups:prune')]
#[Description('Delete expired or orphaned private workspace archives and operation receipts')]
class PruneWorkspaceBackups extends Command
{
    public function handle(WorkspaceBackups $backups): int
    {
        $failed = 0;
        $expired = DB::table('workspace_backups')->where(fn (Builder $q) => $q->where('expires_at', '<=', now())
            ->orWhereNull('user_id')->orWhereNull('team_id'));
        foreach ($expired->lazyById(100, 'uuid') as $operation) {
            if (! $backups->remove($operation->uuid)) {
                $failed++;
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
