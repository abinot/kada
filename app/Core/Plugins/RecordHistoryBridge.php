<?php

namespace App\Core\Plugins;

use App\Models\Record;
use App\Models\RecordHistory;
use Illuminate\Support\Facades\DB;

use function Illuminate\Support\defer;

final class RecordHistoryBridge
{
    private bool $running = false;

    public function __construct(private readonly PluginHooks $hooks, private readonly PluginAccess $access) {}

    public function created(RecordHistory $history): void
    {
        if ($this->running || ! $history->user_id || in_array($history->action, ['baseline', 'automation_applied'], true)) {
            return;
        }

        $id = $history->id;
        DB::afterCommit(fn () => $this->publish($id));
    }

    private function publish(int $id, bool $retry = true): void
    {
        $history = RecordHistory::query()->find($id);
        if (! $history) {
            return;
        }
        $record = Record::withTrashed()->find($history->record_id);
        if (! $record || ($record->trashed() && $history->action !== 'deleted')) {
            return;
        }
        $project = $this->access->source($record);
        if (! $project) {
            // Outside transactions the created history precedes pivot and value inserts.
            if ($retry && in_array($history->action, ['created', 'imported'], true)) {
                defer(fn () => $this->publish($id, false));
            }

            return;
        }

        $actor = $history->user;
        $team = $project->team;
        if (! $team || ! $actor?->belongsToTeam($team) || ! $actor->can('view', $project)) {
            return;
        }

        $context = compact('actor', 'team', 'project', 'record', 'history');
        $this->running = true;
        try {
            $this->hooks->dispatch('record.history', $context);
            $this->hooks->dispatch('record.'.$history->action, $context);
        } finally {
            $this->running = false;
        }
    }
}
