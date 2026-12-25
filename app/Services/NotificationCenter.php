<?php

namespace App\Services;

use App\Jobs\DeliverNotification;
use App\Models\Project;
use App\Models\Record;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class NotificationCenter
{
    public const TYPE = 'kada';

    public function __construct(private readonly NotificationPreferences $preferences) {}

    public function send(User $user, string $title, string $body, ?Project $project = null, ?Record $record = null): void
    {
        $this->sendMany([compact('user', 'title', 'body', 'project', 'record')]);
    }

    /**
     * @param  list<array{user: User, title: string, body: string, project: ?Project, record: ?Record}>  $messages
     */
    public function sendMany(array $messages): void
    {
        if ($messages === []) {
            return;
        }

        $items = collect($messages);
        $projectIds = $items->pluck('project.id')->filter()->unique();
        $recordIds = $items->pluck('record.id')->filter()->unique();
        $users = User::query()->whereKey($items->pluck('user.id')->unique())->get()->keyBy('id');
        $projects = $projectIds->isEmpty() ? collect() : Project::query()
            ->with('team')->whereKey($projectIds)->get()->keyBy('id');
        $links = $recordIds->isEmpty() ? collect() : DB::table('project_record')
            ->join('records', 'records.id', '=', 'project_record.record_id')
            ->whereIn('project_id', $projectIds)->whereIn('record_id', $recordIds)
            ->where('is_active', true)->whereNull('records.deleted_at')
            ->get(['project_id', 'record_id', 'records.uuid'])
            ->keyBy(fn (object $link): string => $link->project_id.':'.$link->record_id);

        $rows = $jobs = $channels = [];
        $actor = Auth::user();
        $policy = $projects->isEmpty() ? null : NotificationAccess::policy(
            array_values(array_filter([...$users->pluck('id'), $actor?->id])), array_values($projects->pluck('team_id')->all()),
        );
        $now = now();

        foreach ($messages as $message) {
            $user = $users->get($message['user']->id);
            if (! $user) {
                continue;
            }
            $project = $projects->get($message['project']?->id);
            $record = $message['record'];
            $url = null;
            if ($message['project'] || $record) {
                if (! $project?->team || ! $policy->view($user, $project) || ($actor && ! $policy->view($actor, $project))) {
                    continue;
                }

                $params = ['current_team' => $project->team, 'project' => $project];
                if ($record) {
                    $link = $links->get($project->id.':'.$record->id);
                    if (! $link) {
                        continue;
                    }
                    $params['record'] = $link->uuid;
                }
                $url = route($record ? 'projects.records.show' : 'projects.show', $params, false);
            }

            $id = (string) Str::uuid7();
            $channels[$user->id] ??= array_keys($this->preferences->destinations($user));
            $rows[] = [
                'id' => $id,
                'type' => self::TYPE,
                'notifiable_type' => $user->getMorphClass(),
                'notifiable_id' => $user->id,
                'project_id' => $project?->id,
                'record_id' => $record?->id,
                'data' => json_encode([
                    'title' => $message['title'],
                    'body' => $message['body'],
                    'url' => $url,
                    'channels' => array_fill_keys($channels[$user->id], 'queued'),
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'created_at' => $now,
                'updated_at' => $now,
            ];
            foreach ($channels[$user->id] as $channel) {
                $jobs[] = new DeliverNotification($id, $channel);
            }
        }

        foreach (array_chunk($rows, 250) as $chunk) {
            DatabaseNotification::query()->insert($chunk);
        }
        foreach ($jobs as $job) {
            dispatch($job)->afterCommit();
        }
    }

    /**
     * @return Builder<DatabaseNotification>
     */
    public function visibleTo(User $user, ?string $id = null): Builder
    {
        $query = $user->notifications()->getQuery()->where('type', self::TYPE);
        if ($id !== null) {
            $query->whereKey($id);
        }
        $projects = app(ProjectAccess::class)->visibleProjects($user)->select('projects.id');

        return $query->where(function (Builder $query) use ($projects): void {
            $query->whereNull('project_id')->orWhereIn('project_id', $projects);
        })->where(function (Builder $query): void {
            $query->whereNull('record_id')->orWhereExists(function (QueryBuilder $link): void {
                $link->from('project_record')
                    ->join('records', 'records.id', '=', 'project_record.record_id')
                    ->whereColumn('project_record.project_id', 'notifications.project_id')
                    ->whereColumn('project_record.record_id', 'notifications.record_id')
                    ->where('project_record.is_active', true)->whereNull('records.deleted_at');
            });
        });
    }

    public function unreadCount(User $user): int
    {
        return $this->visibleTo($user)->whereNull('read_at')->count();
    }

    public function markRead(User $user, string $id): void
    {
        $this->visibleTo($user, $id)->firstOrFail()->markAsRead();
    }

    public function markAllRead(User $user): void
    {
        $this->visibleTo($user)->reorder()->whereNull('read_at')->update(['read_at' => now()]);
    }
}
