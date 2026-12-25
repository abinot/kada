<?php

namespace App\Jobs;

use App\Services\ErrorMonitor;
use App\Services\ProjectRealtime;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class PublishProjectChanges implements ShouldQueue
{
    use Queueable;

    /** @param  list<string>  $projects */
    public function __construct(public readonly array $projects) {}

    public function handle(ProjectRealtime $realtime): void
    {
        try {
            $realtime->publish($this->projects);
        } catch (Throwable $error) {
            ErrorMonitor::report($error);
        }
    }
}
