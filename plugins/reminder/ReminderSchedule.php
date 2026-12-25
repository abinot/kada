<?php

namespace Plugins\Reminder;

use App\Models\RecordValue;
use Carbon\CarbonImmutable;
use DateTimeInterface;

final class ReminderSchedule
{
    public const FREQUENCIES = [
        'none' => 'بدون تکرار',
        'daily' => 'هر روز',
        'weekly' => 'هر هفته',
        'monthly' => 'هر ماه',
    ];

    public static function local(DateTimeInterface|string $value, string $timezone): CarbonImmutable
    {
        return CarbonImmutable::parse($value, $timezone)->setTimezone($timezone);
    }

    /**
     * The status row keeps its legacy string value. Its auxiliary date is the indexed
     * next wake-up; the JSON holds the originating scope and a bounded event journal.
     *
     * @return array<string, mixed>
     */
    public static function state(?RecordValue $status): array
    {
        return $status?->value_text ? json_decode($status->value_text, true, flags: JSON_THROW_ON_ERROR) : [];
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public static function recordEvent(RecordValue $status, array $state, string $event, ?CarbonImmutable $next, ?int $actor = null): void
    {
        $state['history'][] = ['event' => $event, 'at' => now()->toIso8601String(), 'user_id' => $actor];
        $state['history'] = array_slice($state['history'], -50);
        $status->value_text = json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $status->value_date = $next?->utc();
    }

    /**
     * @param  array{enabled: bool, start: string, end: string, interval: int}  $pre
     */
    public static function nextAlert(CarbonImmutable $due, array $pre, CarbonImmutable $from): CarbonImmutable
    {
        if (! $pre['enabled'] || $due->lte($from)) {
            return $due;
        }

        $start = self::local($pre['start'].' '.$due->toTimeString(), $due->timezoneName);
        $days = max(0, (int) $start->startOfDay()->diffInDays($from->startOfDay(), false));
        $candidate = $start->addDays(intdiv($days, $pre['interval']) * $pre['interval']);
        if ($candidate->lt($from)) {
            $candidate = $candidate->addDays($pre['interval']);
        }

        return $candidate->lt($due) && $candidate->toDateString() <= $pre['end'] ? $candidate : $due;
    }

    /**
     * Always calculate from the original wall clock so that a short month or a DST
     * adjustment cannot permanently shift subsequent occurrences.
     *
     * @param  'daily'|'weekly'|'monthly'  $recurrence
     */
    public static function nextOccurrence(CarbonImmutable $anchor, string $recurrence, CarbonImmutable $now): CarbonImmutable
    {
        $days = max(0, (int) $anchor->startOfDay()->diffInDays($now->startOfDay(), false));
        $step = match ($recurrence) {
            'daily' => $days,
            'weekly' => intdiv($days, 7),
            'monthly' => ($now->year - $anchor->year) * 12 + $now->month - $anchor->month,
        };

        do {
            $next = match ($recurrence) {
                'daily' => $anchor->addDays($step),
                'weekly' => $anchor->addWeeks($step),
                'monthly' => $anchor->addMonthsNoOverflow($step),
            };
            $step++;
        } while ($next->lte($now));

        return $next;
    }
}
