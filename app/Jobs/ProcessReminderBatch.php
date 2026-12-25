<?php

namespace App\Jobs;

use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Plugins\Reminder\ReminderProcessor;

class ProcessReminderBatch implements ShouldQueue
{
    use Batchable, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [15, 60];

    /** @param list<int> $recordIds */
    public function __construct(public array $recordIds) {}

    public function handle(ReminderProcessor $processor): void
    {
        if (! $this->batch()?->cancelled()) {
            $processor->process($this->recordIds);
        }
    }
}
