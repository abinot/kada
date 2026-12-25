<?php

namespace App\Services\Backups;

use App\Models\Team;
use App\Models\User;
use Generator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class WorkspaceExporter
{
    public const COLUMNS = [
        'projects' => ['id', 'uuid', 'name', 'description', 'settings', 'protect_manager_records', 'created_at', 'updated_at'],
        'import_batches' => ['id', 'project_id', 'user_id', 'original_filename', 'format', 'record_count', 'file_size', 'status', 'metadata', 'reverted_at', 'reverted_by', 'created_at', 'updated_at'],
        'records' => ['id', 'uuid', 'title', 'note', 'created_by', 'import_batch_id', 'import_source', 'created_at', 'updated_at', 'deleted_at'],
        'project_record' => ['id', 'project_id', 'record_id', 'added_by', 'is_active', 'editor_memberships', 'created_at', 'updated_at'],
        'record_values' => ['id', 'record_id', 'parent_id', 'key', 'label', 'value_type', 'value_string', 'value_text', 'value_number', 'value_date', 'value_boolean', 'attachment_token', 'sort_order', 'kind', 'plugin_slug', 'created_at', 'updated_at'],
        'record_histories' => ['id', 'record_id', 'user_id', 'user_name', 'action', 'changes', 'snapshot', 'created_at'],
        'record_comments' => ['id', 'project_id', 'record_id', 'user_id', 'user_name', 'body', 'mentions', 'created_at', 'updated_at'],
        'record_views' => ['id', 'project_id', 'user_id', 'name', 'shared', 'settings', 'created_at', 'updated_at'],
    ];

    /**
     * Export raw typed columns, including plugin rows and inactive links. Never flatten by key.
     *
     * @return Generator<int, array{string, array<string, mixed>}>
     */
    public function rows(Team $team, User $owner): Generator
    {
        yield ['workspace', ['name' => $team->name, 'uuid' => $team->uuid]];

        $members = DB::table('team_members')->join('users', 'users.id', '=', 'team_members.user_id')
            ->where('team_members.team_id', $team->id)->select('team_members.id', 'user_id', 'users.uuid');
        foreach ($members->lazyById(250, 'team_members.id', 'id') as $member) {
            yield ['member', (array) $member];
        }

        $projects = DB::table('projects')->where('team_id', $team->id)->whereNull('deleted_at')->select('id');
        $links = DB::table('project_record')->whereIn('project_id', $projects);
        $records = (clone $links)->select('record_id')->union($this->templates($team, $projects));
        $projectIds = (clone $projects)->pluck('id')->flip()->all();
        $externalReminders = [];
        $statuses = DB::table('record_values')->whereIn('record_id', $records)->where('plugin_slug', 'reminder')
            ->where('key', 'status')->whereNotNull('value_text')->select('id', 'record_id', 'value_text');
        foreach ($statuses->lazyById(250) as $status) {
            $state = json_decode($status->value_text, true, flags: JSON_THROW_ON_ERROR);
            if (isset($state['project_id']) && ! isset($projectIds[$state['project_id']])) {
                $externalReminders[$status->record_id] = true;
            }
        }
        $tables = [
            'projects' => clone $projects,
            'import_batches' => DB::table('import_batches')->where('team_id', $team->id)->whereIn('project_id', $projects)
                ->where('operation', 'import')->whereIn('status', ['completed', 'reverted']),
            'records' => DB::table('records')->whereIn('id', $records),
            'project_record' => $links,
            'record_values' => DB::table('record_values')->whereIn('record_id', $records),
            'record_histories' => DB::table('record_histories')->whereIn('record_id', $records),
            'record_comments' => DB::table('record_comments')->whereIn('project_id', $projects)
                ->whereExists(fn (Builder $q) => $q->from('project_record')
                    ->whereColumn('project_record.project_id', 'record_comments.project_id')
                    ->whereColumn('project_record.record_id', 'record_comments.record_id')),
            'record_views' => DB::table('record_views')->whereIn('project_id', $projects)
                ->where(fn (Builder $q) => $q->where('shared', true)->orWhere('user_id', $owner->id)),
        ];

        $files = [];
        foreach ($tables as $name => $query) {
            foreach ($query->select(self::COLUMNS[$name])->lazyById(100) as $row) {
                if (($row->plugin_slug ?? null) === 'reminder' && isset($externalReminders[$row->record_id])) {
                    continue;
                }
                if (($row->plugin_slug ?? null) === 'framework' && $row->key === '__reminders') {
                    $schedules = json_decode($row->value_text, true, flags: JSON_THROW_ON_ERROR);
                    $local = array_filter($schedules, fn (array $schedule): bool => isset($projectIds[$schedule['project_id'] ?? null]));
                    if ($local === []) {
                        continue;
                    }
                    $row->value_text = json_encode($local, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                }
                $pluginProject = isset($row->plugin_slug) ? self::pluginProject($row->plugin_slug, $row->key) : null;
                if ($pluginProject !== null && ! isset($projectIds[$pluginProject])) {
                    continue;
                }
                if (isset($row->attachment_token)) {
                    $files[$row->record_id][$row->attachment_token] = true;
                }
                if (isset($row->snapshot)) {
                    $snapshot = json_decode($row->snapshot, true, flags: JSON_THROW_ON_ERROR);
                    foreach ($snapshot['rows'] ?? [] as $field) {
                        if (isset($field['token'])) {
                            $files[$row->record_id][$field['token']] = true;
                        }
                    }
                }

                yield [$name, (array) $row];
            }
        }

        yield from $this->activations($team, $projects, $records);
        foreach (array_chunk(array_keys($files), 250) as $ids) {
            foreach (DB::table('records')->whereIn('id', $ids)->pluck('uuid', 'id') as $id => $uuid) {
                foreach (array_keys($files[$id]) as $token) {
                    yield from $this->attachment($id, $uuid, $token);
                }
            }
        }
    }

    public static function pluginProject(string $slug, string $key): ?int
    {
        $prefix = match ($slug) {
            'automation' => 'last_rule:',
            'connector' => 'api_result:',
            default => null,
        };

        return $prefix && str_starts_with($key, $prefix) ? (int) substr($key, strlen($prefix)) : null;
    }

    private function templates(Team $team, Builder $projects): Builder
    {
        return DB::table('record_values as kind')
            ->join('record_values as scope', 'kind.record_id', '=', 'scope.record_id')
            ->join('record_values as target', 'kind.record_id', '=', 'target.record_id')
            ->where('kind.plugin_slug', 'framework')->where('kind.key', '__kind')->where('kind.value_string', 'template')
            ->where('scope.plugin_slug', 'framework')->where('scope.key', '__scope_type')
            ->where('target.plugin_slug', 'framework')->where('target.key', '__scope_id')
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $q) => $q->where('scope.value_string', 'team')->where('target.value_string', (string) $team->id))
                ->orWhere(fn (Builder $q) => $q->where('scope.value_string', 'project')->whereIn('target.value_string', $projects)))
            ->select('kind.record_id');
    }

    /** @return Generator<int, array{string, array<string, mixed>}> */
    private function activations(Team $team, Builder $projects, Builder $records): Generator
    {
        $query = DB::table('plugin_activations as a')->join('plugins as p', 'p.id', '=', 'a.plugin_id')
            ->select('a.id', 'p.slug', 'p.manifest', 'a.scope_type', 'a.scope_id', 'a.settings')
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $q) => $q->where('scope_type', 'team')->where('scope_id', $team->id))
                ->orWhere(fn (Builder $q) => $q->where('scope_type', 'project')->whereIn('scope_id', $projects))
                ->orWhere(fn (Builder $q) => $q->whereIn('scope_type', ['record', 'template'])->whereIn('scope_id', $records)));

        foreach ($query->lazyById(100, 'a.id', 'id') as $activation) {
            $manifest = json_decode($activation->manifest, true, flags: JSON_THROW_ON_ERROR);
            $settings = json_decode($activation->settings ?? '[]', true, flags: JSON_THROW_ON_ERROR);
            $public = [];
            foreach ($manifest['settings'] ?? [] as $key => $field) {
                if (($field['type'] ?? '') !== 'secret' && isset($settings[$key])) {
                    $public[$key] = $settings[$key];
                }
            }

            yield ['activation', ['slug' => $activation->slug, 'type' => $activation->scope_type, 'scope' => $activation->scope_id, 'settings' => $public]];
        }
    }

    /** @return Generator<int, array{string, array<string, mixed>}> */
    private function attachment(int $id, string $uuid, string $token): Generator
    {
        throw_unless(Str::isUuid($uuid) && Str::isUuid($token), RuntimeException::class);
        $path = 'record-files/'.$uuid.'/'.$token;
        $disk = Storage::disk('local');
        $size = $disk->size($path);
        $stream = $disk->readStream($path);
        throw_unless(is_resource($stream), RuntimeException::class);
        try {
            yield ['file', ['record_id' => $id, 'token' => $token, 'size' => $size]];
            while (! feof($stream)) {
                $chunk = fread($stream, 192 * 1024);
                throw_if($chunk === false || ($chunk === '' && ! feof($stream)), RuntimeException::class);
                $size -= strlen($chunk);
                yield ['chunk', ['data' => base64_encode($chunk)]];
            }
            throw_unless($size === 0, RuntimeException::class);
            yield ['end', []];
        } finally {
            fclose($stream);
        }
    }
}
