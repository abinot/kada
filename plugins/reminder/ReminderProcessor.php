<?php

namespace Plugins\Reminder;

use App\Models\Record;
use App\Models\RecordValue;
use App\Models\Team;
use App\Models\User;
use App\Services\NotificationAccess;
use App\Services\NotificationCenter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ReminderProcessor
{
    public function __construct(private readonly ReminderService $reminders, private readonly NotificationCenter $center) {}

    /** @param list<int> $recordIds */
    public function process(array $recordIds): void
    {
        DB::transaction(function () use ($recordIds): void {
            $records = Record::query()->whereKey($recordIds)->orderBy('id')->lockForUpdate()
                ->with(['projects.team.members' => fn ($query) => $query->select('users.id')])->get();
            $groups = $this->reminders->rowsFor($recordIds);
            $teamIds = $records->pluck('projects')->collapse()->pluck('team_id')->unique()->values()->all();
            $activations = $this->reminders->activations($recordIds, $teamIds);
            $states = $groups->map(fn (Collection $rows): array => ReminderSchedule::state($rows->get(ReminderService::KEY_STATUS)));
            $ownerIds = $records->map(fn (Record $record): ?int => $states[$record->id]['owner_id'] ?? $record->created_by);
            $policy = NotificationAccess::policy(
                array_values($ownerIds->filter()->all()),
                $teamIds,
                array_values($records->all()),
            );
            $messages = $updates = [];
            $now = CarbonImmutable::now();

            foreach ($records as $record) {
                $rows = $groups->get($record->id);
                $status = $rows?->get(ReminderService::KEY_STATUS);
                if (! $status || $status->value_string !== 'pending') {
                    continue;
                }
                $state = $states[$record->id];
                if ($state !== [] && (! $status->value_date || $status->value_date->gt($now))) {
                    continue;
                }

                $reminder = $this->reminders->fromRows($rows);
                $project = $this->reminders->source($record, $reminder['project_id']);
                $due = $reminder['due_at'];
                if (! $project?->team instanceof Team || ! $due || ! $rows->has(ReminderService::KEY_NOTIFIED_AT)
                    || ! $this->reminders->permitted($activations, $record->id, $project->team_id, write: true)) {
                    continue;
                }
                $members = $project->team->members;
                $owner = $members->find($reminder['owner_id'] ?? $record->created_by);
                if (! $owner instanceof User || ! $policy->view($owner, $project) || ! $policy->updateRecord($owner, $project, $record)) {
                    continue;
                }

                $localNow = $now->setTimezone($reminder['timezone']);
                $legacy = $state === [];
                if ($legacy || ($due->gt($localNow) && $status->value_date->lt($localNow->startOfDay()))) {
                    $state += ['project_id' => $project->id, 'owner_id' => $owner->id, 'timezone' => $reminder['timezone']];
                    $next = $legacy && $reminder['notified_at'] ? null : ReminderSchedule::nextAlert($due, $reminder['pre_notify'], $localNow->startOfDay());
                    ReminderSchedule::recordEvent($status, $state, 'به‌روزرسانی برنامه', $next);
                    if (! $next || $next->gt($now)) {
                        $updates[] = $status->getAttributes();

                        continue;
                    }
                }

                $isPreAlert = $due->gt($localNow);
                $title = ($isPreAlert ? 'پیش‌یادآوری: ' : 'سررسید: ').($record->title ?: $project->name);
                $body = $reminder['message']."\n".$due->format('Y-m-d H:i').' ('.$reminder['timezone'].')';
                $recipients = $reminder['show_all'] ? $members : $members->whereIn('id', $reminder['recipient_ids'] ?: [$owner->id]);
                foreach ($recipients as $user) {
                    $messages[] = compact('user', 'title', 'body', 'project', 'record');
                }

                if ($isPreAlert) {
                    $next = ReminderSchedule::nextAlert($due, $reminder['pre_notify'], $localNow->addSecond());
                    ReminderSchedule::recordEvent($status, $state, 'پیش‌یادآوری', $next);
                } else {
                    $rows[ReminderService::KEY_NOTIFIED_AT]->value_date = $now->utc();
                    $next = $this->advanceRecurrence($rows, $reminder, $state, $localNow);
                    ReminderSchedule::recordEvent($status, $state, 'اعلان سررسید', $next);
                }

                foreach ($rows as $row) {
                    if ($row->isDirty()) {
                        $updates[] = $row->getAttributes();
                    }
                }
            }

            // The inbox and the wake-up cursor commit together. Replayed batches
            // re-read that cursor under the same record locks as manual edits.
            $this->center->sendMany($messages);
            if ($updates !== []) {
                RecordValue::query()->upsert($updates, ['id'], ['value_date', 'value_text']);
            }
        }, attempts: 3);
    }

    /**
     * @param  Collection<string, RecordValue>  $rows
     * @param  array<string, mixed>  $reminder
     * @param  array<string, mixed>  $state
     */
    private function advanceRecurrence(Collection $rows, array $reminder, array &$state, CarbonImmutable $now): ?CarbonImmutable
    {
        if ($reminder['recurrence'] === 'none') {
            return null;
        }

        $anchor = ReminderSchedule::local($state['anchor'], $reminder['timezone']);
        $due = ReminderSchedule::nextOccurrence($anchor, $reminder['recurrence'], $now);
        $rows[ReminderService::KEY_DUE_AT]->value_date = $due->utc();
        $pre = $reminder['pre_notify'];
        if ($pre['enabled']) {
            $previous = ReminderSchedule::local($state['original_due'] ?? $reminder['due_at'], $reminder['timezone']);
            $shift = (int) $previous->startOfDay()->diffInDays($due->startOfDay(), false);
            foreach (['start', 'end'] as $key) {
                $pre[$key] = ReminderSchedule::local($pre[$key], $reminder['timezone'])->addDays($shift)->toDateString();
            }
            $rows[ReminderService::KEY_PRE_NOTIFY]->value_text = json_encode($pre, JSON_THROW_ON_ERROR);
        }
        unset($state['original_due']);

        return ReminderSchedule::nextAlert($due, $pre, $now->addSecond());
    }
}
