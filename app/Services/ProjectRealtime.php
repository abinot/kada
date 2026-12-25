<?php

namespace App\Services;

use App\Jobs\PublishProjectChanges;
use App\Models\ImportBatch;
use App\Models\Project;
use App\Models\RecordComment;
use App\Models\RecordHistory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

use function Illuminate\Support\defer;

class ProjectRealtime
{
    /** @var array<int, true> */
    private array $records = [];

    /** @var array<int, true> */
    private array $projects = [];

    public static function listen(): void
    {
        RecordHistory::created(static fn (RecordHistory $history) => self::changed(record: $history->record_id));
        RecordComment::saved(static fn (RecordComment $comment) => self::changed(project: $comment->project_id));
        RecordComment::deleted(static fn (RecordComment $comment) => self::changed(project: $comment->project_id));
        Project::updated(static fn (Project $project) => self::changed(project: $project->id));
        ImportBatch::saved(static function (ImportBatch $batch): void {
            if ($batch->project_id && $batch->operation !== 'export') {
                self::changed(project: $batch->project_id);
            }
        });
    }

    private static function changed(?int $record = null, ?int $project = null): void
    {
        DB::afterCommit(static function () use ($record, $project): void {
            $changes = app(self::class);
            $first = ! $changes->records && ! $changes->projects;
            if ($record !== null) {
                $changes->records[$record] = true;
            }
            if ($project !== null) {
                $changes->projects[$project] = true;
            }
            if ($first) {
                // Initial history can precede pivot creation; coalesce imports at request/job end.
                defer(static fn () => $changes->flush());
            }
        });
    }

    public function flush(): void
    {
        try {
            foreach (array_chunk(array_keys($this->records), 500) as $records) {
                $ids = DB::table('project_record')->whereIn('record_id', $records)->distinct()->pluck('project_id');
                foreach ($ids as $id) {
                    $this->projects[$id] = true;
                }
            }
            foreach (array_chunk(array_keys($this->projects), 100) as $ids) {
                $projects = Project::query()->whereKey($ids)->pluck('uuid', 'id');
                if ($projects->isEmpty()) {
                    continue;
                }
                $versions = [];
                $channels = [];
                foreach ($projects as $id => $uuid) {
                    $versions[] = ['project_id' => $id, 'revision' => (string) Str::uuid()];
                    if (is_string($uuid) && Str::isUuid($uuid)) {
                        $channels[] = $uuid;
                    }
                }
                DB::table('project_revisions')->upsert($versions, ['project_id'], ['revision']);
                if ($this->enabled()) {
                    PublishProjectChanges::dispatch($channels);
                }
            }
        } catch (Throwable $error) {
            ErrorMonitor::report($error);
        } finally {
            $this->projects = $this->records = [];
        }
    }

    public function enabled(): bool
    {
        $config = config('operations.realtime');

        return $config['enabled'] && filled($config['secret'])
            && preg_match('/^[a-zA-Z0-9_-]+$/D', (string) $config['id'])
            && preg_match('/^[a-zA-Z0-9_-]+$/D', (string) $config['key'])
            && preg_match('/^[a-zA-Z0-9.-]+$/D', (string) $config['host'])
            && $config['port'] > 0 && $config['port'] <= 65535
            && ($config['scheme'] === 'https' || ($config['scheme'] === 'http' && ! app()->isProduction()));
    }

    public function channel(string $uuid): string
    {
        return 'private-kada.project.'.$uuid;
    }

    public function socketUrl(): string
    {
        $scheme = config('operations.realtime.scheme') === 'https' ? 'wss' : 'ws';

        return $scheme.'://'.$this->host().'/app/'.config('operations.realtime.key').'?protocol=7&client=kada&version=1.0';
    }

    public function authorize(string $uuid, string $socket): string
    {
        return config('operations.realtime.key').':'.$this->signature($socket.':'.$this->channel($uuid));
    }

    /** @param  list<string>  $uuids */
    public function publish(array $uuids): void
    {
        if (! $this->enabled() || $uuids === []) {
            return;
        }

        $body = json_encode([
            'name' => 'kada.project.changed', 'channels' => array_map($this->channel(...), $uuids), 'data' => '{}',
        ], JSON_THROW_ON_ERROR);
        $path = '/apps/'.config('operations.realtime.id').'/events';
        $query = http_build_query([
            'auth_key' => config('operations.realtime.key'), 'auth_timestamp' => time(),
            'auth_version' => '1.0', 'body_md5' => md5($body),
        ], '', '&', PHP_QUERY_RFC3986);
        $signature = $this->signature("POST\n{$path}\n{$query}");
        $url = config('operations.realtime.scheme').'://'.$this->host().$path.'?'.$query.'&auth_signature='.$signature;

        Http::withoutRedirecting()->connectTimeout(1)->timeout(3)->withBody($body, 'application/json')->post($url)->throw();
    }

    private function signature(string $message): string
    {
        return hash_hmac('sha256', $message, (string) config('operations.realtime.secret'));
    }

    private function host(): string
    {
        return config('operations.realtime.host').':'.config('operations.realtime.port');
    }
}
