<?php

namespace Plugins\Reminder;

use App\Core\Plugins\PluginManager;
use App\Core\Plugins\PluginRecordData;
use App\Enums\PluginScope;
use App\Models\Plugin;
use App\Models\Record;
use App\Models\RecordValue;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use RuntimeException;

class ReminderService
{
    public const PLUGIN = 'reminder';

    public const KEY_MESSAGE = 'message';

    public const KEY_DUE_AT = 'due_at';

    public const KEY_STATUS = 'status';

    public const KEY_NOTIFIED_AT = 'notified_at';

    public const KEY_SHOW_ME = 'show_me';

    public const KEY_SHOW_ALL = 'show_all';

    public const KEY_RECIPIENT_IDS = 'recipient_ids';

    public const KEY_PRE_NOTIFY = 'pre_notify';

    public const DEFAULT_PREVIEW_LIMIT = 15;

    public function __construct(
        private readonly PluginRecordData $data,
        private readonly PluginManager $manager,
    ) {}

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function schedule(Record $record, string $message, DateTimeInterface|string $dueAt, array $options = []): array
    {
        $this->authorize($record, 'reminders.write');

        $due = $dueAt instanceof DateTimeInterface ? Carbon::instance($dueAt) : Carbon::parse($dueAt);

        $this->data->set($record, self::PLUGIN, self::KEY_MESSAGE, $message, 'text');
        $this->data->set($record, self::PLUGIN, self::KEY_DUE_AT, $due, 'datetime');
        $this->data->set($record, self::PLUGIN, self::KEY_STATUS, 'pending', 'string');
        $this->data->set($record, self::PLUGIN, self::KEY_NOTIFIED_AT, null, 'datetime');

        $custom = $this->normalizeOptions($options);

        // Keep the legacy simple reminder writing only the four base values.
        $showMe = $custom['show_me'];
        $showAll = $custom['show_all'];
        $recipients = $custom['recipient_ids'];
        $preNotify = $custom['pre_notify'];

        if ($recipients !== []) {
            $showMe = false;
            $showAll = false;
        } elseif ($showAll) {
            $showMe = true;
        }

        $defaultOptions = $showMe === true && ! $showAll && $recipients === [] && ! $preNotify['enabled'];

        if ($defaultOptions) {
            $this->data->remove($record, self::PLUGIN, self::KEY_SHOW_ME);
            $this->data->remove($record, self::PLUGIN, self::KEY_SHOW_ALL);
            $this->data->remove($record, self::PLUGIN, self::KEY_RECIPIENT_IDS);
            $this->data->remove($record, self::PLUGIN, self::KEY_PRE_NOTIFY);
        } else {
            $this->data->set($record, self::PLUGIN, self::KEY_SHOW_ME, $showMe, 'boolean');
            $this->data->set($record, self::PLUGIN, self::KEY_SHOW_ALL, $showAll, 'boolean');
            $this->data->set($record, self::PLUGIN, self::KEY_RECIPIENT_IDS, array_values($recipients), 'json');
            $this->data->set($record, self::PLUGIN, self::KEY_PRE_NOTIFY, $preNotify, 'json');
        }

        return $this->getReminder($record);
    }

    /**
     * @return array<string, mixed>
     */
    public function getReminder(Record $record): array
    {
        $this->authorize($record, 'records.read');

        $values = $this->data->all($record, self::PLUGIN);

        $showAll = (bool) ($values[self::KEY_SHOW_ALL] ?? false);
        $recipients = $this->normalizeRecipientIds($values[self::KEY_RECIPIENT_IDS] ?? []);

        $showMe = array_key_exists(self::KEY_SHOW_ME, $values)
            ? (bool) $values[self::KEY_SHOW_ME]
            : true;

        if ($recipients !== []) {
            $showMe = false;
            $showAll = false;
        } elseif ($showAll) {
            $showMe = true;
        }

        $preNotify = $this->normalizePreNotify($values[self::KEY_PRE_NOTIFY] ?? []);

        return [
            self::KEY_MESSAGE => $values[self::KEY_MESSAGE] ?? null,
            self::KEY_DUE_AT => $values[self::KEY_DUE_AT] ?? null,
            self::KEY_STATUS => $values[self::KEY_STATUS] ?? null,
            self::KEY_NOTIFIED_AT => $values[self::KEY_NOTIFIED_AT] ?? null,
            self::KEY_SHOW_ME => $showMe,
            self::KEY_SHOW_ALL => $showAll,
            self::KEY_RECIPIENT_IDS => $recipients,
            self::KEY_PRE_NOTIFY => $preNotify,
            'preview_dates' => $preNotify['enabled']
                ? $this->scheduleDates($preNotify['start'], $preNotify['end'], $preNotify['interval'])
                : [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function complete(Record $record): array
    {
        $this->authorize($record, 'reminders.write');

        $this->data->set($record, self::PLUGIN, self::KEY_STATUS, 'done', 'string');

        return $this->getReminder($record);
    }

    public function clear(Record $record): int
    {
        $this->authorize($record, 'reminders.write');

        return $this->data->clear($record, self::PLUGIN);
    }

    public function ensureAccessFor(Record $record): void
    {
        if (! Plugin::query()->where('slug', self::PLUGIN)->exists()) {
            $this->manager->sync();
        }

        if (
            ! $this->manager->allows(self::PLUGIN, 'records.read', PluginScope::Record, $record->id)
            || ! $this->manager->allows(self::PLUGIN, 'reminders.write', PluginScope::Record, $record->id)
        ) {
            $this->manager->activate(
                self::PLUGIN,
                PluginScope::Record,
                $record->id,
                [],
                ['records.read', 'reminders.write'],
            );
        }
    }

    /**
     * Set default reminder behavior coming from a framework template.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function scheduleDefault(Record $record, DateTimeInterface|string $dueAt, array $options = []): array
    {
        $message = is_string($options['message'] ?? null) && trim($options['message']) !== ''
            ? trim($options['message'])
            : 'یادآوری سررسید';

        $options['show_me'] = $options['show_me'] ?? true;
        $options['pre_notify'] = $options['pre_notify'] ?? ['enabled' => false];

        return $this->schedule($record, $message, $dueAt, $options);
    }

    /**
     * @return array<int, string>
     */
    public function scheduleDates(DateTimeInterface|string $start, DateTimeInterface|string $end, int $intervalDays = 1): array
    {
        $startDate = $start instanceof DateTimeInterface ? Carbon::instance($start)->startOfDay() : Carbon::parse($start)->startOfDay();
        $endDate = $end instanceof DateTimeInterface ? Carbon::instance($end)->startOfDay() : Carbon::parse($end)->startOfDay();

        if ($intervalDays < 1) {
            $intervalDays = 1;
        }

        if ($endDate->lt($startDate)) {
            return [];
        }

        $dates = [];
        $cursor = $startDate->copy();
        $guard = 0;

        while ($cursor->lte($endDate) && $guard < 5000) {
            $dates[] = $cursor->format('Y-m-d');
            $cursor->addDays($intervalDays);
            $guard++;
        }

        return $dates;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{show_me: bool, show_all: bool, recipient_ids: array<int, int>, pre_notify: array{enabled: bool, start: string, end: string, interval: int}}
     */
    public function normalizeOptions(array $options): array
    {
        $showAll = (bool) ($options['show_all'] ?? false);
        $showMe = array_key_exists('show_me', $options) ? (bool) $options['show_me'] : true;
        $recipients = $this->normalizeRecipientIds($options['recipient_ids'] ?? []);

        $preNotifyRaw = is_array($options['pre_notify'] ?? null) ? $options['pre_notify'] : [];
        $preNotify = $this->normalizePreNotify($preNotifyRaw);

        return [
            'show_me' => $showMe,
            'show_all' => $showAll,
            'recipient_ids' => $recipients,
            'pre_notify' => $preNotify,
        ];
    }

    /**
     * @return array{enabled: bool, start: string, end: string, interval: int}
     */
    private function normalizePreNotify(mixed $value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [];
        }

        if (! is_array($value)) {
            return ['enabled' => false, 'start' => '', 'end' => '', 'interval' => 1];
        }

        $enabled = (bool) ($value['enabled'] ?? false);
        $start = $this->normalizeDateString($value['start'] ?? '');
        $end = $this->normalizeDateString($value['end'] ?? $value['end_date'] ?? '');
        $interval = $value['interval'] ?? $value['interval_days'] ?? 1;
        $interval = is_numeric($interval) ? (int) $interval : 1;

        if ($interval < 1) {
            $interval = 1;
        }

        if ($enabled && ($start === '' || $end === '')) {
            $enabled = false;
        }

        if ($enabled && Carbon::parse($end)->lt(Carbon::parse($start))) {
            $enabled = false;
        }

        return [
            'enabled' => $enabled,
            'start' => $start,
            'end' => $end,
            'interval' => $interval,
        ];
    }

    /**
     * @return array<int, int>
     */
    private function normalizeRecipientIds(mixed $value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [];
        }

        if (! is_array($value)) {
            return [];
        }

        $ids = [];

        foreach ($value as $item) {
            if (is_numeric($item) && (int) $item > 0) {
                $ids[] = (int) $item;
            }
        }

        return array_values(array_unique($ids));
    }

    private function normalizeDateString(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value)->format('Y-m-d');
        }

        if (! is_string($value) || trim($value) === '') {
            return '';
        }

        try {
            return Carbon::parse($value)->format('Y-m-d');
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * Records with dashboard-visible reminders for the given user id/team ids.
     *
     * @param  array<int, int>  $teamIds
     * @return Collection<int, Record>
     */
    public function visibleRemindersForUser(int $userId, array $teamIds): Collection
    {
        if ($teamIds === []) {
            return collect();
        }

        $records = Record::query()
            ->whereIn('records.id', RecordValue::query()
                ->select('record_id')
                ->where('plugin_slug', self::PLUGIN)
                ->where('key', self::KEY_STATUS)
                ->where('value_string', 'pending'))
            ->whereHas('projects', fn ($query) => $query->whereIn('projects.team_id', $teamIds))
            ->with(['projects' => fn ($query) => $query->whereIn('projects.team_id', $teamIds)])
            ->orderByDesc('updated_at')
            ->get();

        $visible = collect();

        foreach ($records as $record) {
            $values = $this->data->all($record, self::PLUGIN);
            $showAll = (bool) ($values[self::KEY_SHOW_ALL] ?? false);
            $showMe = array_key_exists(self::KEY_SHOW_ME, $values)
                ? (bool) $values[self::KEY_SHOW_ME]
                : true;
            $recipients = $this->normalizeRecipientIds($values[self::KEY_RECIPIENT_IDS] ?? []);

            if ($recipients !== []) {
                $showMe = false;
                $showAll = false;
            } elseif ($showAll) {
                $showMe = true;
            }

            $isOwner = (int) ($record->created_by ?? 0) === $userId;
            $deadlineOnly = ! $showAll && ! $showMe && $recipients === [];

            if ($deadlineOnly) {
                $dueValue = $values[self::KEY_DUE_AT] ?? null;

                try {
                    $dueAt = $dueValue instanceof DateTimeInterface
                        ? Carbon::instance($dueValue)
                        : (is_string($dueValue) && $dueValue !== '' ? Carbon::parse($dueValue) : null);
                } catch (\Throwable) {
                    $dueAt = null;
                }

                if ($isOwner && $dueAt !== null && $dueAt->lte(now())) {
                    $visible->push($record);
                }

                continue;
            }

            if ($showAll || ($showMe && $isOwner) || in_array($userId, $recipients, true)) {
                $visible->push($record);
            }
        }

        return $visible->values();
    }

    private function authorize(Record $record, string $permission): void
    {
        if (! $this->manager->allows(self::PLUGIN, $permission, PluginScope::Record, $record->id)) {
            throw new RuntimeException(
                "Reminder plugin is not allowed to [{$permission}] for record [{$record->id}]."
            );
        }
    }
}
