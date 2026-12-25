<?php

namespace Plugins\Reminder;

use App\Core\Plugins\PluginManager;
use App\Core\Plugins\PluginRecordData;
use App\Enums\PluginScope;
use App\Models\Plugin;
use App\Models\PluginActivation;
use App\Models\Project;
use App\Models\Record;
use App\Models\RecordValue;
use App\Models\Team;
use App\Models\User;
use App\Services\NotificationAccess;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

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
    public function schedule(Record $record, string $message, DateTimeInterface|string $dueAt, array $options = [], ?Project $project = null): array
    {
        $creating = $record->wasRecentlyCreated && DB::transactionLevel() > 0;

        return DB::transaction(function () use ($record, $message, $dueAt, $options, $project, $creating): array {
            $record = Record::query()->lockForUpdate()->findOrFail($record->id);
            $status = $this->values($record)->where('key', self::KEY_STATUS)->first();
            $state = ReminderSchedule::state($status);
            $project = $this->authorize($record, $project, $state, true, $creating && ! $status);

            $timezone = $options['timezone'] ?? ($dueAt instanceof DateTimeInterface ? $dueAt->getTimezone()->getName() : config('app.timezone'));
            $recurrence = $options['recurrence'] ?? 'none';
            Validator::make(compact('timezone', 'recurrence', 'message'), [
                'timezone' => ['required', 'timezone:all'],
                'recurrence' => ['required', Rule::in(array_keys(ReminderSchedule::FREQUENCIES))],
                'message' => ['required', 'string', 'max:1000'],
            ])->validate();

            $due = ReminderSchedule::local($dueAt, $timezone)->setMicrosecond(0);
            $custom = $this->normalizeOptions($options);
            $this->validateRecipients($project, $custom['recipient_ids']);
            $pre = $custom['pre_notify'];
            if ($pre['enabled'] && $pre['end'] > $due->toDateString()) {
                throw ValidationException::withMessages(['preNotifyEnd' => 'پایان بازه نباید بعد از سررسید باشد.']);
            }

            $signature = hash('sha256', json_encode([
                $message, $due->toIso8601String(), $timezone, $recurrence, $custom,
            ], JSON_THROW_ON_ERROR));
            if ($status?->value_string === 'pending' && ($state['signature'] ?? null) === $signature) {
                return $this->read($record);
            }

            $state = [
                'signature' => $signature,
                'project_id' => $project?->id,
                'owner_id' => auth()->id(),
                'timezone' => $timezone,
                'recurrence' => $recurrence,
                'anchor' => $due->toDateTimeString(),
                'history' => $state['history'] ?? [],
            ];
            $this->data->set($record, self::PLUGIN, self::KEY_MESSAGE, $message, 'text');
            $this->data->set($record, self::PLUGIN, self::KEY_DUE_AT, $due->utc(), 'datetime');
            $this->data->set($record, self::PLUGIN, self::KEY_NOTIFIED_AT, null, 'datetime');
            $status = $this->data->set($record, self::PLUGIN, self::KEY_STATUS, 'pending', 'string');
            $next = ReminderSchedule::nextAlert($due, $pre, CarbonImmutable::now($timezone)->startOfMinute());
            ReminderSchedule::recordEvent($status, $state, 'تنظیم یادآور', $next, auth()->user()?->id);
            $status->save();

            if ($custom['show_me'] && ! $custom['show_all'] && ! $pre['enabled']) {
                $this->values($record)->whereIn('key', array_keys($custom))->delete();
            } else {
                foreach ($custom as $key => $value) {
                    $this->data->set($record, self::PLUGIN, $key, $value, is_array($value) ? 'json' : 'boolean');
                }
            }

            return $this->read($record);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function getReminder(Record $record, ?Project $project = null): array
    {
        $rows = $this->values($record)->get()->keyBy(fn (RecordValue $row): string => $row->key);
        $this->authorize($record, $project, ReminderSchedule::state($rows->get(self::KEY_STATUS)));

        return $this->fromRows($rows, true);
    }

    /** @return Builder<RecordValue> */
    private function values(Record $record): Builder
    {
        return RecordValue::query()->forPlugin(self::PLUGIN)->whereBelongsTo($record);
    }

    /** @return array<string, mixed> */
    private function read(Record $record): array
    {
        return $this->fromRows($this->values($record)->get()->keyBy(fn (RecordValue $row): string => $row->key), true);
    }

    /**
     * @param  Collection<string, RecordValue>  $rows
     * @return array<string, mixed>
     */
    public function fromRows(Collection $rows, bool $preview = false): array
    {
        $state = ReminderSchedule::state($rows->get(self::KEY_STATUS));
        $values = $rows->map(fn (RecordValue $row): mixed => $row->typedValue())->all();
        $options = $this->normalizeOptions($values);
        $preNotify = $options['pre_notify'];
        $timezone = $state['timezone'] ?? config('app.timezone');

        foreach ([self::KEY_DUE_AT, self::KEY_NOTIFIED_AT] as $key) {
            $values[$key] = isset($values[$key]) ? ReminderSchedule::local($values[$key], $timezone) : null;
        }

        return $options + [
            self::KEY_MESSAGE => $values[self::KEY_MESSAGE] ?? null,
            self::KEY_DUE_AT => $values[self::KEY_DUE_AT] ?? null,
            self::KEY_STATUS => $values[self::KEY_STATUS] ?? null,
            self::KEY_NOTIFIED_AT => $values[self::KEY_NOTIFIED_AT] ?? null,
            'timezone' => $timezone,
            'owner_id' => $state['owner_id'] ?? null,
            'project_id' => $state['project_id'] ?? null,
            'recurrence' => $state['recurrence'] ?? 'none',
            'history' => array_reverse($state['history'] ?? []),
            'preview_dates' => $preview && $preNotify['enabled']
                ? $this->scheduleDates($preNotify['start'], $preNotify['end'], $preNotify['interval'])
                : [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function complete(Record $record, ?Project $project = null): array
    {
        return $this->changeStatus($record, $project);
    }

    /** @return array<string, mixed> */
    public function snooze(Record $record, int $minutes = 15, ?Project $project = null): array
    {
        Validator::make(compact('minutes'), ['minutes' => ['integer', 'min:1', 'max:10080']], [
            'minutes.*' => 'زمان تعویق باید بین یک دقیقه و یک هفته باشد.',
        ])->validate();

        return $this->changeStatus($record, $project, $minutes);
    }

    /** @return array<string, mixed> */
    private function changeStatus(Record $record, ?Project $project, ?int $minutes = null): array
    {
        return DB::transaction(function () use ($record, $project, $minutes): array {
            $record = Record::query()->lockForUpdate()->findOrFail($record->id);
            $status = $this->values($record)->where('key', self::KEY_STATUS)->firstOrFail();
            $state = ReminderSchedule::state($status);
            $this->authorize($record, $project, $state, true);
            if ($status->value_string !== 'pending') {
                return $this->read($record);
            }

            if ($minutes !== null) {
                $reminder = $this->read($record);
                $due = $reminder['due_at'];
                $now = CarbonImmutable::now($due->timezoneName);
                $base = $reminder['notified_at'] ? $now : $due->max($now);
                $next = $base->addMinutes($minutes)->setMicrosecond(0);
                $state['original_due'] ??= $due->toDateString();
                $this->data->set($record, self::PLUGIN, self::KEY_DUE_AT, $next->utc(), 'datetime');
                $this->data->set($record, self::PLUGIN, self::KEY_NOTIFIED_AT, null, 'datetime');
                ReminderSchedule::recordEvent($status, $state, "تعویق {$minutes} دقیقه‌ای", $next, auth()->user()?->id);
            } else {
                $status->value_string = 'done';
                ReminderSchedule::recordEvent($status, $state, 'انجام شد', null, auth()->user()?->id);
            }
            $status->save();

            return $this->read($record);
        });
    }

    public function clear(Record $record, ?Project $project = null): int
    {
        return DB::transaction(function () use ($record, $project): int {
            $record = Record::query()->lockForUpdate()->findOrFail($record->id);
            $status = $this->values($record)->where('key', self::KEY_STATUS)->first();
            $this->authorize($record, $project, ReminderSchedule::state($status), true);

            return $this->data->clear($record, self::PLUGIN);
        });
    }

    public function ensureAccessFor(Record $record, ?Project $project = null): void
    {
        $creating = $record->wasRecentlyCreated && DB::transactionLevel() > 0 && ! $this->values($record)->exists();
        $scope = $this->authorizeProject($record, $project, true, $creating);

        if (! Plugin::query()->where('slug', self::PLUGIN)->exists()) {
            $this->manager->setup();
        }
        $activations = $this->activations([$record->id], $scope ? [$scope->team_id] : []);
        abort_unless($this->permitted($activations, $record->id, $scope?->team_id, write: true, allowNew: true), 403);
        if (! $activations->has(PluginScope::Record->scopeKey($record->id)) && ! $activations->has(PluginScope::Global->scopeKey())) {
            $this->manager->activate(
                self::PLUGIN,
                PluginScope::Record,
                $record->id,
                [],
                ['records.read', 'reminders.write'],
            );
        }
    }

    public function defaultInterval(Project $project, ?Record $record = null): ?int
    {
        $activations = $this->activations($record ? [$record->id] : [], [$project->team_id]);
        if (! $this->permitted($activations, $record?->id, $project->team_id, write: true, allowNew: true)) {
            return null;
        }

        $team = $activations->get(PluginScope::Team->scopeKey($project->team_id));

        return max(1, min(365, (int) ($team?->settings['interval_days'] ?? 1)));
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
     * @return array{show_me: bool, show_all: bool, recipient_ids: list<int>, pre_notify: array{enabled: bool, start: string, end: string, interval: int}}
     */
    public function normalizeOptions(array $options): array
    {
        $showAll = (bool) ($options['show_all'] ?? false);
        $showMe = array_key_exists('show_me', $options) ? (bool) $options['show_me'] : true;
        $recipients = $this->normalizeRecipientIds($options['recipient_ids'] ?? []);

        if ($recipients !== []) {
            $showMe = $showAll = false;
        } elseif ($showAll) {
            $showMe = true;
        }
        $preNotify = $this->normalizePreNotify($options['pre_notify'] ?? []);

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
     * @return list<int>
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
        $user = User::query()->findOrFail($userId);

        return $this->dashboardItems($user, array_values($teamIds))->pluck('record');
    }

    /**
     * @param  list<int>  $teamIds
     * @return Collection<int, array{record: Record, project: Project, message: string, due_at: CarbonImmutable, timezone: string, recurrence: string}>
     */
    public function dashboardItems(User $user, array $teamIds): Collection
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
            ->with('projects.team')
            ->orderBy('id')
            ->get();

        $ids = array_values($records->pluck('id')->all());
        $groups = $this->rowsFor($ids);
        $activations = $this->activations($ids, $teamIds);
        $policy = NotificationAccess::policy([$user->id], $teamIds);
        $visible = collect();

        foreach ($records as $record) {
            if (! $groups->has($record->id)) {
                continue;
            }

            $reminder = $this->fromRows($groups[$record->id]);
            $project = $this->source($record, $reminder['project_id']);
            if (! $project || ! in_array($project->team_id, $teamIds, true) || ! $reminder['due_at']) {
                continue;
            }
            if (! $this->permitted($activations, $record->id, $project->team_id)
                || ! $policy->view($user, $project) || $reminder['status'] !== 'pending') {
                continue;
            }

            $owner = ($reminder['owner_id'] ?? $record->created_by) === $user->id;
            if ($reminder['show_all'] || in_array($user->id, $reminder['recipient_ids'], true)
                || ($owner && ! $reminder['recipient_ids'] && ($reminder['show_me'] || $reminder['due_at']->lte(now())))) {
                $record->setRelation('projects', $record->projects->where('id', $project->id)->values());
                $visible->push([
                    'record' => $record, 'project' => $project,
                    'message' => $reminder['message'], 'due_at' => $reminder['due_at'],
                    'timezone' => $reminder['timezone'], 'recurrence' => $reminder['recurrence'],
                ]);
            }
        }

        return $visible->sortBy('due_at')->values();
    }

    public function source(Record $record, ?int $projectId): ?Project
    {
        $project = $projectId ? $record->projects->find($projectId)
            : ($record->projects->count() === 1 ? $record->projects->first() : null);

        return $project instanceof Project && $project->getRelation('pivot')->is_active && $project->team ? $project : null;
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, Collection<string, RecordValue>>
     */
    public function rowsFor(array $ids): Collection
    {
        $groups = [];
        $values = RecordValue::query()->forPlugin(self::PLUGIN)->whereIn('record_id', $ids)->get();
        foreach ($values as $row) {
            $groups[$row->record_id][$row->key] = $row;
        }

        return collect($groups)->map(fn (array $rows): Collection => collect($rows));
    }

    /**
     * @param  list<int>  $ids
     * @param  list<int>  $teamIds
     * @return Collection<string, PluginActivation>
     */
    public function activations(array $ids, array $teamIds): Collection
    {
        $keys = array_map(fn (int $id): string => PluginScope::Record->scopeKey($id), $ids);
        foreach (array_unique($teamIds) as $id) {
            $keys[] = PluginScope::Team->scopeKey($id);
        }

        return PluginActivation::query()->whereHas('plugin', fn ($query) => $query->where('slug', self::PLUGIN))
            ->whereIn('scope_key', [...$keys, PluginScope::Global->scopeKey()])->get()->keyBy('scope_key');
    }

    /** @param Collection<string, PluginActivation> $activations */
    public function permitted(Collection $activations, ?int $id, ?int $teamId, bool $write = false, bool $allowNew = false): bool
    {
        $team = $teamId ? $activations->get(PluginScope::Team->scopeKey($teamId)) : null;
        if ($team && ! $this->allows($team, $write)) {
            return false;
        }
        $record = $id ? $activations->get(PluginScope::Record->scopeKey($id)) : null;
        $activation = $record ?? $activations->get(PluginScope::Global->scopeKey());

        return $activation ? $this->allows($activation, $write) : $allowNew;
    }

    private function allows(PluginActivation $activation, bool $write): bool
    {
        return $activation->enabled && in_array('records.read', $activation->permissions ?? [], true)
            && (! $write || in_array('reminders.write', $activation->permissions ?? [], true));
    }

    /** @param list<int> $ids */
    private function validateRecipients(?Project $project, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $members = $project?->team instanceof Team ? $project->team->members()->whereKey($ids)->get() : collect();
        $policy = $project ? NotificationAccess::policy($ids, [$project->team_id]) : null;
        if ($members->count() !== count($ids) || $members->contains(fn (User $user): bool => ! $policy->view($user, $project))) {
            throw ValidationException::withMessages(['recipientIds' => 'گیرندگان باید به این پروژه دسترسی داشته باشند.']);
        }
    }

    /** @param array<string, mixed> $state */
    private function authorize(Record $record, ?Project $project, array $state, bool $write = false, bool $creating = false): ?Project
    {
        $scope = $this->authorizeProject($record, $project, $write, $creating);
        $activations = $this->activations([$record->id], $scope ? [$scope->team_id] : []);
        abort_unless($this->permitted($activations, $record->id, $scope?->team_id, $write), 403,
            'مجوز افزونهٔ یادآور برای این رکورد فعال نیست.');
        if (isset($state['project_id']) && $scope?->id !== $state['project_id']) {
            throw new AuthorizationException;
        }

        return $scope;
    }

    private function authorizeProject(Record $record, ?Project $project, bool $write, bool $creating = false): ?Project
    {
        $projects = $record->projects()->wherePivot('is_active', true)->get();
        if (! $project && $projects->isEmpty() && auth()->id() !== null && $record->created_by === auth()->id()
            && ! DB::table('project_record')->where('record_id', $record->id)->exists()) {
            return null;
        }

        $scope = $project ? $projects->find($project->id) : ($projects->count() === 1 ? $projects->first() : null);
        if (! $scope instanceof Project || $record->trashed()) {
            throw new AuthorizationException;
        }
        Gate::authorize('view', $scope);
        if ($creating && $record->created_by === auth()->id() && $projects->count() === 1
            && ! DB::table('project_record')->where('record_id', $record->id)->where('project_id', '!=', $scope->id)->exists()) {
            Gate::authorize('createRecord', $scope);
        } elseif ($write) {
            Gate::authorize('updateRecord', [$scope, $record]);
        }

        return $scope;
    }
}
