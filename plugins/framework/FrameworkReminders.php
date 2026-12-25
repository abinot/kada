<?php

namespace Plugins\Framework;

use App\Core\Plugins\PluginManager;
use App\Core\Plugins\PluginRecordData;
use App\Enums\PluginScope;
use App\Models\Project;
use App\Models\Record;
use App\Models\User;
use App\Services\NotificationCenter;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Plugins\Reminder\ReminderService;

class FrameworkReminders
{
    private const PRIMARY = '__primary_reminder';

    public const SCHEDULES = '__reminders';

    public const NEXT = '__next_reminder_at';

    public function __construct(
        private readonly PluginRecordData $data,
        private readonly PluginManager $manager,
    ) {}

    /** @param  array<string, mixed>  $definition */
    public function sync(Record $record, ?Project $project, array $definition, ?string $status, bool $manualReminder): void
    {
        $metadata = $this->data->all($record, FrameworkService::PLUGIN);
        if (! isset($metadata[self::PRIMARY]) && ! isset($metadata[self::SCHEDULES]) && ! in_array(true, array_column($definition['reminders'], 'enabled'), true)) {
            return;
        }

        if ($project && app(ReminderService::class)->defaultInterval($project, $record) === null) {
            return;
        }

        $active = $this->active($record, $definition, $status);
        if ($manualReminder) {
            $this->data->remove($record, FrameworkService::PLUGIN, self::PRIMARY);
        } elseif (isset($active[0]) || isset($metadata[self::PRIMARY])) {
            $this->syncPrimary($record, $project, $active[0] ?? null, $metadata[self::PRIMARY] ?? null);
        }

        unset($active[0]);
        if ($active !== [] || isset($metadata[self::SCHEDULES])) {
            $previous = json_decode($metadata[self::SCHEDULES] ?? '[]', true, flags: JSON_THROW_ON_ERROR);
            $this->store($record, $this->schedules($active, $previous, $project?->id));
        }
    }

    /**
     * Only replace or cancel a reminder that still matches our last write. A subsequent
     * manual reminder in the shared primary slot belongs to the user.
     *
     * @param  array<string, mixed>|null  $config
     */
    private function syncPrimary(Record $record, ?Project $project, ?array $config, ?string $previous): void
    {
        $service = app(ReminderService::class);
        $service->ensureAccessFor($record, $project);
        $existing = $service->getReminder($record, $project);
        if ($existing['due_at'] !== null && $this->signature($existing) !== $previous) {
            $this->data->remove($record, FrameworkService::PLUGIN, self::PRIMARY);

            return;
        }

        if (! $config) {
            if ($existing['due_at'] !== null) {
                $service->clear($record, $project);
            }
            $this->data->remove($record, FrameworkService::PLUGIN, self::PRIMARY);

            return;
        }

        $due = $config['due_at'];
        $options = [
            'message' => $config['message'] ?? 'یادآوری سررسید',
            'show_me' => $config['show_me'],
            'pre_notify' => [
                'enabled' => true,
                'start' => $due->subDays($config['days_before'])->toDateString(),
                'end' => $due->toDateString(),
                'interval' => $config['interval_days'],
            ],
        ];
        if ($existing['due_at'] !== null && $previous === $this->signature(['due_at' => $due] + $options)) {
            return;
        }

        $reminder = $service->schedule($record, $options['message'], $due, $options, $project);
        $this->data->set($record, FrameworkService::PLUGIN, self::PRIMARY, $this->signature($reminder));
    }

    /** @param  array<string, mixed>  $reminder */
    private function signature(array $reminder): string
    {
        return hash('sha256', json_encode([
            $reminder['due_at']->format('Y-m-d H:i:s'), $reminder['message'], $reminder['show_me'],
            $reminder['show_all'] ?? false, $reminder['recipient_ids'] ?? [], $reminder['pre_notify'],
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<string, mixed>  $definition
     * @return array<int, array<string, mixed>>
     */
    private function active(Record $record, array $definition, ?string $status): array
    {
        $values = FrameworkService::values($record);
        $visible = FrameworkWorkflow::visibleFields($definition, $values, $status);
        $active = [];
        foreach ($definition['reminders'] as $index => $config) {
            $key = $config['due_field'];
            $due = $values[$key] ?? null;
            if (! $config['enabled'] || ! isset($visible[$key]) || ! $due instanceof DateTimeInterface
                || (! empty($config['statuses']) && ! in_array($status, $config['statuses'], true))) {
                continue;
            }
            $active[$index] = $config + ['due_at' => CarbonImmutable::instance($due), 'label' => $visible[$key]['label']];
        }

        return $active;
    }

    /**
     * @param  array<int, array<string, mixed>>  $active
     * @param  array<string, array<string, mixed>>  $previous
     * @return array<string, array<string, mixed>>
     */
    private function schedules(array $active, array $previous, ?int $projectId): array
    {
        $schedules = [];
        foreach ($active as $config) {
            $key = $config['due_field'];
            $due = $config['due_at'];
            $dueAt = $due->toDateTimeString();
            $last = ($previous[$key]['due_at'] ?? null) === $dueAt ? ($previous[$key]['last_at'] ?? null) : null;
            $next = $due->subDays($config['days_before']);
            while ($last !== null && $next->toDateTimeString() <= $last) {
                if ($next->gte($due)) {
                    $next = null;
                    break;
                }
                $next = $next->addDays($config['interval_days'])->min($due);
            }
            $schedules[$key] = [
                'project_id' => $projectId,
                'label' => $config['label'],
                'message' => $config['message'] ?? 'یادآوری سررسید',
                'due_at' => $dueAt,
                'last_at' => $last,
                'next_at' => $next?->toDateTimeString(),
            ];
        }

        return $schedules;
    }

    /** @param  array<string, array<string, mixed>>  $schedules */
    private function store(Record $record, array $schedules): void
    {
        if ($schedules === []) {
            $this->data->remove($record, FrameworkService::PLUGIN, self::SCHEDULES);
        } else {
            $this->data->set($record, FrameworkService::PLUGIN, self::SCHEDULES, $schedules, 'json');
        }

        $next = array_filter(array_column($schedules, 'next_at'));
        if ($next === []) {
            $this->data->remove($record, FrameworkService::PLUGIN, self::NEXT);
        } else {
            $this->data->set($record, FrameworkService::PLUGIN, self::NEXT, min($next), 'datetime');
        }
    }

    public function dispatchDue(int $recordId, FrameworkService $framework): void
    {
        DB::transaction(function () use ($recordId, $framework): void {
            $record = Record::query()->lockForUpdate()->find($recordId);
            if (! $record) {
                return;
            }
            $schedules = json_decode($this->data->get($record, FrameworkService::PLUGIN, self::SCHEDULES, '[]'), true, flags: JSON_THROW_ON_ERROR);
            $projectId = reset($schedules)['project_id'] ?? null;
            $project = Project::query()->whereKey($projectId)
                ->whereHas('activeRecords', fn (Builder $query) => $query->whereKey($recordId))->first();
            $user = $record->creator;
            if (! $project || ! $user instanceof User || ! $user->can('view', $project)) {
                $this->store($record, []);

                return;
            }

            if (! $this->manager->allows(FrameworkService::PLUGIN, 'frameworks.read', PluginScope::Team, $project->team_id)
                || app(ReminderService::class)->defaultInterval($project, $record) === null) {
                return;
            }

            $template = $framework->appliedTemplate($record, PluginScope::Team, $project->team_id);
            $active = $template ? $this->active($record, $template, $framework->status($record)) : [];
            unset($active[0]);
            $schedules = $this->schedules($active, $schedules, $projectId);
            $now = now()->toDateTimeString();
            foreach ($schedules as $key => $schedule) {
                if ($schedule['next_at'] === null || $schedule['next_at'] > $now) {
                    continue;
                }
                app(NotificationCenter::class)->send(
                    $user,
                    'سررسید '.$schedule['label'],
                    $schedule['message'].' | '.$schedule['due_at'],
                    $project,
                    $record,
                );
                $schedules[$key]['last_at'] = $now;
            }
            $this->store($record, $this->schedules($active, $schedules, $projectId));
        });
    }
}
