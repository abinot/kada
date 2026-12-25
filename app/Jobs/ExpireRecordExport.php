<?php

namespace App\Jobs;

use App\Models\ImportBatch;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ExpireRecordExport implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $uuid) {}

    public function handle(): void
    {
        $batch = ImportBatch::where('uuid', $this->uuid)->where('operation', 'export')->first();
        if (! Str::isUuid($this->uuid) || $batch?->isDownloadable()) {
            return;
        }
        Storage::disk('local')->delete('record-transfers/export/'.$this->uuid);
        $batch?->update(['status' => 'expired']);
    }
}
