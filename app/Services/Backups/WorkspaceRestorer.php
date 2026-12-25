<?php

namespace App\Services\Backups;

use App\Enums\PluginScope;
use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use Generator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class WorkspaceRestorer
{
    /** @var array<int, int> */
    private array $projects = [];

    /** @var array<int, int> */
    private array $batches = [];

    /** @var array<int, int> */
    private array $records = [];

    /** @var array<int, string> */
    private array $recordUuids = [];

    /** @var array<string, string> */
    private array $uuids = [];

    /** @var array<int, int> */
    private array $values = [];

    /** @var array<int, int> */
    private array $valueRecords = [];

    /** @var array<int, int> */
    private array $parents = [];

    /** @var array<int, int> */
    private array $users = [];

    /** @var array<int, int> */
    private array $memberships = [];

    /** @var array<int, string> */
    private array $templateScopes = [];

    /** @var array<int, array{int, int}> */
    private array $templateTargets = [];

    /** @var array<int, array<string, string>> */
    private array $attachments = [];

    /** @var list<string> */
    private array $written = [];

    /**
     * Consume only authenticated rows inside the operation's transaction. This instance
     * belongs to one operation so rollback can also remove its newly written files.
     *
     * @param  Generator<int, array{string, array<string, mixed>}>  $rows
     */
    public function restore(Team $source, User $owner, Generator $rows): Team
    {
        throw_unless(DB::transactionLevel() > 0 && $rows->valid(), RuntimeException::class);
        [$header, $workspace] = $rows->current();
        throw_unless($header === 'workspace' && $workspace['uuid'] === $source->uuid, RuntimeException::class);
        $team = Team::create(['name' => mb_substr($workspace['name'], 0, 230).' (بازیابی)', 'is_personal' => false]);
        $membership = $team->memberships()->create(['user_id' => $owner->id, 'role' => TeamRole::Owner]);
        $members = $source->members()->pluck('users.id', 'users.uuid');
        $plugins = DB::table('plugins')->pluck('id', 'slug');

        $rows->next();
        while ($rows->valid()) {
            [$section, $row] = $rows->current();
            $id = $row['id'] ?? null;
            if (isset(WorkspaceExporter::COLUMNS[$section])) {
                $columns = WorkspaceExporter::COLUMNS[$section];
                throw_if(array_keys($row) !== $columns || ! is_int($id) || $id < 1, RuntimeException::class);
                unset($row['id']);
            }

            switch ($section) {
                case 'member':
                    $userId = $members->get($row['uuid']);
                    if ($userId !== null) {
                        $this->users[$row['user_id']] = $userId;
                    }
                    if ($userId === $owner->id) {
                        $this->memberships[$row['id']] = $membership->id;
                    }
                    break;
                case 'projects':
                    $row['team_id'] = $team->id;
                    $row['uuid'] = $this->uuids[$row['uuid']] = (string) Str::uuid();
                    $this->projects[$id] = DB::table('projects')->insertGetId($row);
                    break;
                case 'import_batches':
                    $row['uuid'] = (string) Str::uuid();
                    $row['project_id'] = $this->projects[$row['project_id']];
                    $row['team_id'] = $team->id;
                    $row['user_id'] = $this->users[$row['user_id']] ?? $owner->id;
                    $row['reverted_by'] = $this->users[$row['reverted_by']] ?? null;
                    if ($row['metadata'] !== null) {
                        $metadata = json_decode($row['metadata'], true, flags: JSON_THROW_ON_ERROR);
                        if (isset($metadata['destinations'])) {
                            $metadata['destinations'] = $this->mapIds($metadata['destinations'], $this->projects);
                        }
                        $row['metadata'] = json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                    }
                    $this->batches[$id] = DB::table('import_batches')->insertGetId($row);
                    break;
                case 'records':
                    $row['uuid'] = $this->recordUuids[$id] = $this->uuids[$row['uuid']] = (string) Str::uuid();
                    $row['created_by'] = $this->users[$row['created_by']] ?? null;
                    $row['import_batch_id'] = $this->batches[$row['import_batch_id']] ?? null;
                    $this->records[$id] = DB::table('records')->insertGetId($row);
                    break;
                case 'project_record':
                    $row['project_id'] = $this->projects[$row['project_id']];
                    $row['record_id'] = $this->records[$row['record_id']];
                    $row['added_by'] = $this->users[$row['added_by']] ?? null;
                    if ($row['editor_memberships'] !== null) {
                        $row['editor_memberships'] = $this->remapList($row['editor_memberships'], $this->memberships);
                    }
                    DB::table('project_record')->insert($row);
                    break;
                case 'record_values':
                    $this->value($id, $row);
                    break;
                case 'record_histories':
                    $this->history($row);
                    break;
                case 'record_comments':
                    $row['project_id'] = $this->projects[$row['project_id']];
                    $row['record_id'] = $this->records[$row['record_id']];
                    $row['user_id'] = $this->users[$row['user_id']] ?? null;
                    DB::table('record_comments')->insert($row);
                    break;
                case 'record_views':
                    $row['project_id'] = $this->projects[$row['project_id']];
                    $row['user_id'] = $this->users[$row['user_id']] ?? $owner->id;
                    DB::table('record_views')->insert($row);
                    break;
                case 'activation':
                    if ($plugin = $plugins->get($row['slug'])) {
                        $scope = PluginScope::from($row['type']);
                        $scopeId = match ($scope) {
                            PluginScope::Team => $team->id,
                            PluginScope::Project => $this->projects[$row['scope']],
                            PluginScope::Record, PluginScope::Template => $this->records[$row['scope']],
                            default => throw new RuntimeException,
                        };
                        DB::table('plugin_activations')->insert([
                            'plugin_id' => $plugin, 'scope_type' => $scope->value, 'scope_id' => $scopeId,
                            'scope_key' => $scope->scopeKey($scopeId), 'settings' => $this->remapSettings($row['settings']),
                            'enabled' => false, 'created_at' => now(), 'updated_at' => now(),
                        ]);
                    }
                    break;
                case 'file':
                    $this->file($row, $rows);
                    break;
                default:
                    throw new RuntimeException;
            }
            $rows->next();
        }

        throw_unless($this->attachments === [], RuntimeException::class);
        $this->linkValues($team);

        return $team;
    }

    public function rollbackFiles(): void
    {
        if ($this->written !== []) {
            Storage::disk('local')->delete($this->written);
        }
    }

    /** @param  array<string, mixed>  $row */
    private function value(int $id, array $row): void
    {
        $record = $row['record_id'];
        $row['record_id'] = $this->records[$record];
        $this->valueRecords[$id] = $record;
        if ($row['parent_id'] !== null) {
            $this->parents[$id] = $row['parent_id'];
            $row['parent_id'] = null;
        }
        if ($row['value_type'] === 'relation' && $row['value_string'] !== null) {
            $target = $this->records[$row['value_string']] ?? null;
            $row['value_string'] = $target === null ? null : (string) $target;
        }
        if ($row['attachment_token'] !== null) {
            $row['attachment_token'] = $this->token($record, $row['attachment_token']);
        }
        if ($row['plugin_slug'] === 'framework') {
            if ($row['key'] === '__applied_template') {
                $row['value_string'] = $this->uuids[$row['value_string']] ?? null;
            } elseif ($row['key'] === '__reminders') {
                $schedules = json_decode($row['value_text'], true, flags: JSON_THROW_ON_ERROR);
                foreach ($schedules as $key => $schedule) {
                    $schedules[$key]['project_id'] = $this->projects[$schedule['project_id']] ?? throw new RuntimeException;
                }
                $row['value_text'] = json_encode($schedules, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            } elseif ($row['key'] === '__scope_type') {
                throw_unless(in_array($row['value_string'], ['team', 'project'], true), RuntimeException::class);
                $this->templateScopes[$record] = $row['value_string'];
            } elseif ($row['key'] === '__scope_id') {
                $this->templateTargets[$id] = [$record, (int) $row['value_string']];
            }
        }
        if ($row['plugin_slug'] === 'reminder' && $row['key'] === 'recipient_ids' && $row['value_text'] !== null) {
            $row['value_text'] = $this->remapList($row['value_text'], $this->users);
        }
        if ($row['plugin_slug'] === 'reminder' && $row['key'] === 'status' && $row['value_text'] !== null) {
            $state = json_decode($row['value_text'], true, flags: JSON_THROW_ON_ERROR);
            $state['project_id'] = $this->projects[$state['project_id'] ?? null] ?? null;
            $state['owner_id'] = $this->users[$state['owner_id'] ?? null] ?? null;
            foreach ($state['history'] ?? [] as $index => $event) {
                $state['history'][$index]['user_id'] = $this->users[$event['user_id'] ?? null] ?? null;
            }
            $row['value_text'] = json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }
        $project = WorkspaceExporter::pluginProject($row['plugin_slug'] ?? '', $row['key']);
        if ($project !== null) {
            $row['key'] = Str::before($row['key'], ':').':'.$this->projects[$project];
        }

        $this->values[$id] = DB::table('record_values')->insertGetId($row);
    }

    private function linkValues(Team $team): void
    {
        foreach ($this->parents as $child => $parent) {
            $seen = [$child => true];
            $ancestor = $parent;
            while ($ancestor !== null) {
                throw_if(isset($seen[$ancestor]) || ($this->valueRecords[$ancestor] ?? null) !== $this->valueRecords[$child], RuntimeException::class);
                $seen[$ancestor] = true;
                $ancestor = $this->parents[$ancestor] ?? null;
            }
            DB::table('record_values')->where('id', $this->values[$child])->update(['parent_id' => $this->values[$parent]]);
        }
        foreach ($this->templateTargets as $id => [$record, $target]) {
            $scope = $this->templateScopes[$record] === 'team' ? $team->id : $this->projects[$target];
            DB::table('record_values')->where('id', $this->values[$id])->update(['value_string' => (string) $scope]);
        }
    }

    /** @param  array<string, mixed>  $row */
    private function history(array $row): void
    {
        $record = $row['record_id'];
        $row['record_id'] = $this->records[$record];
        $row['user_id'] = $this->users[$row['user_id']] ?? null;
        if ($row['snapshot'] !== null) {
            $snapshot = json_decode($row['snapshot'], true, flags: JSON_THROW_ON_ERROR);
            foreach ($snapshot['rows'] ?? [] as $index => $field) {
                if (isset($field['token'])) {
                    $snapshot['rows'][$index]['token'] = $this->token($record, $field['token']);
                }
                if ($field['type'] === 'relation') {
                    $snapshot['rows'][$index]['value'] = $this->records[$field['value']] ?? null;
                }
            }
            $row['snapshot'] = json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }
        DB::table('record_histories')->insert($row);
    }

    /** @param  array<int, int>  $map */
    private function remapList(string $json, array $map): string
    {
        $ids = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        return json_encode($this->mapIds($ids, $map), JSON_THROW_ON_ERROR);
    }

    /**
     * @param  list<int>  $ids
     * @param  array<int, int>  $map
     * @return list<int>
     */
    private function mapIds(array $ids, array $map): array
    {
        $mapped = [];
        foreach ($ids as $id) {
            if (isset($map[$id])) {
                $mapped[] = $map[$id];
            }
        }

        return $mapped;
    }

    /** @param  array<string, mixed>  $settings */
    private function remapSettings(array $settings): string
    {
        array_walk_recursive($settings, function (mixed &$value, int|string $key): void {
            if (is_string($value) && in_array($key, ['project', 'project_uuid'], true)) {
                $value = $this->uuids[$value] ?? null;
            }
        });

        return json_encode($settings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    private function token(int $record, string $old): string
    {
        throw_unless(Str::isUuid($old), RuntimeException::class);

        return $this->attachments[$record][$old] ??= (string) Str::uuid();
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  Generator<int, array{string, array<string, mixed>}>  $rows
     */
    private function file(array $row, Generator $rows): void
    {
        $record = $row['record_id'];
        $token = $this->attachments[$record][$row['token']] ?? throw new RuntimeException;
        $path = 'record-files/'.$this->recordUuids[$record].'/'.$token;
        $stream = fopen('php://temp', 'w+b');
        throw_if($stream === false, RuntimeException::class);
        try {
            $rows->next();
            while ($rows->valid() && $rows->current()[0] === 'chunk') {
                $bytes = base64_decode($rows->current()[1]['data'], true);
                throw_if($bytes === false || fwrite($stream, $bytes) !== strlen($bytes), RuntimeException::class);
                $rows->next();
            }
            throw_unless($rows->valid() && $rows->current()[0] === 'end' && ftell($stream) === $row['size'] && rewind($stream), RuntimeException::class);
            $this->written[] = $path;
            throw_unless(Storage::disk('local')->put($path, $stream, 'private'), RuntimeException::class);
            unset($this->attachments[$record][$row['token']]);
            if ($this->attachments[$record] === []) {
                unset($this->attachments[$record]);
            }
        } finally {
            fclose($stream);
        }
    }
}
