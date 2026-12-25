<?php

namespace App\Console\Commands;

use App\Jobs\ProcessReminderBatch;
use App\Models\RecordValue;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Plugins\Reminder\ReminderService;

class ProcessReminders extends Command
{
    protected $signature = 'kada:reminders:process';

    protected $description = 'صف‌بندی یادآورها و پیش‌آگاهی‌های سررسیده';

    public function handle(): int
    {
        RecordValue::query()->forPlugin(ReminderService::PLUGIN)
            ->where('key', ReminderService::KEY_STATUS)->where('value_string', 'pending')
            ->where(function (Builder $query): void {
                $query->where('value_date', '<=', now()->utc())->orWhereNull('value_text');
            })
            ->whereHas('record.projects', fn (Builder $query) => $query->where('project_record.is_active', true))
            ->select('id', 'record_id')->chunkById(500, function (Collection $rows): void {
                $jobs = $rows->pluck('record_id')->unique()->chunk(50)
                    ->map(fn (Collection $ids): ProcessReminderBatch => new ProcessReminderBatch(array_values($ids->all())));
                Bus::batch($jobs)->name('kada:reminders')->allowFailures()->dispatch();
            });

        return self::SUCCESS;
    }
}
