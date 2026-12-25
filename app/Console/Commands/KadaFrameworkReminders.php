<?php

namespace App\Console\Commands;

use App\Models\RecordValue;
use Illuminate\Console\Command;
use Plugins\Framework\FrameworkReminders;
use Plugins\Framework\FrameworkService;
use Throwable;

class KadaFrameworkReminders extends Command
{
    protected $signature = 'kada:framework:reminders';

    protected $description = 'ارسال یادآورهای سررسیدهای تکمیلی چهارچوب‌ها';

    public function handle(FrameworkReminders $reminders, FrameworkService $framework): int
    {
        $due = RecordValue::query()->forPlugin(FrameworkService::PLUGIN)
            ->where('key', FrameworkReminders::NEXT)
            ->where('value_date', '<=', now())
            ->whereHas('record')
            ->select(['id', 'record_id'])
            ->lazyById(100);

        $result = self::SUCCESS;
        foreach ($due as $row) {
            try {
                $reminders->dispatchDue($row->record_id, $framework);
            } catch (Throwable $exception) {
                report($exception);
                $result = self::FAILURE;
            }
        }

        return $result;
    }
}
