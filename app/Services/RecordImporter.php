<?php

namespace App\Services;

use App\Jobs\ProcessRecordTransfer;
use App\Models\ImportBatch;
use App\Models\Project;
use App\Models\Record;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * @phpstan-type Options array{mapping?: list<mixed>, current_only?: bool, preserve_uuids?: bool}
 * @phpstan-type Preview array{errors: list<string>, total: int, invalid_count: int, valid_count: int, key_stats: array<string, int>, unique_keys: int, max_depth: int, has_nested: bool, duplicate_uuids: int, sources: list<string>, destinations: list<int>, samples: list<array<string, mixed>>, records?: list<array<string, mixed>>}
 */
class RecordImporter
{
    public function __construct(private RecordImportSource $source = new RecordImportSource) {}

    /**
     * The legacy service API can return raw records. Livewire only receives
     * bounded statistics and samples; writes always reopen the uploaded file.
     *
     * @param  Options  $options
     * @return array<string, mixed>
     */
    public function preview(UploadedFile $file, ?Project $project = null, array $options = [], bool $includeRecords = true): array
    {
        $format = $this->source->format($file);
        $rows = $this->source->rows($file->getRealPath(), $format);

        return ['format' => $format] + $this->inspect($rows, $project, auth()->user(), $options, $includeRecords);
    }

    /** @param  Options  $options */
    public function importFile(Project $project, UploadedFile $file, array $options = [], bool $queue = false): ImportBatch
    {
        $user = auth()->user();
        $this->authorizeImport($user, $project);
        $preview = $this->preview($file, $project, $options, false);
        $this->ensureValid($preview);

        return DB::transaction(function () use ($project, $user, $file, $preview, $options, $queue): ImportBatch {
            $batch = $this->newBatch($project, $user, $file, $options, $preview);
            if (! $queue) {
                return $this->write($batch, $this->source->rows($file->getRealPath(), $batch->format), $project, $user);
            }

            $path = $batch->privatePath();
            try {
                if (! Storage::disk('local')->putFileAs(dirname($path), $file, basename($path), 'private')) {
                    throw new RuntimeException('ذخیرهٔ فایل ورودی ناموفق بود.');
                }
                ProcessRecordTransfer::dispatch($batch->id)->afterCommit();
            } catch (Throwable $exception) {
                Storage::disk('local')->delete($path);
                throw $exception;
            }

            return $batch;
        });
    }

    /**
     * @param  list<array<string, mixed>>  $records
     * @param  Options  $options
     * @param  array<string, mixed>|null  $previewData
     */
    public function import(Project $project, array $records, UploadedFile $file, array $options = [], ?array $previewData = null): ImportBatch
    {
        $user = auth()->user();
        $this->authorizeImport($user, $project);
        $rows = $records === [] ? [] : array_combine(range(1, count($records)), $records);
        $preview = $this->inspect($rows, $project, $user, $options);
        $this->ensureValid($preview);

        return DB::transaction(function () use ($project, $user, $rows, $file, $preview, $options): ImportBatch {
            $batch = $this->newBatch($project, $user, $file, $options, $preview);

            return $this->write($batch, $rows, $project, $user);
        });
    }

    public function runQueued(ImportBatch $batch, Project $project, User $user): void
    {
        $this->authorizeImport($user, $project);
        abort_unless($batch->operation === 'import' && $batch->user_id === $user->id && $batch->project_id === $project->id, 403);
        $path = Storage::disk('local')->path($batch->privatePath());
        $preview = $this->inspect($this->source->rows($path, $batch->format), $project, $user, $batch->metadata['options']);
        $this->ensureValid($preview);
        DB::transaction(fn () => $this->write($batch, $this->source->rows($path, $batch->format), $project, $user));
    }

    private function authorizeImport(?User $user, Project $project): void
    {
        abort_unless($user?->can('view', $project) && $user->can('createRecord', $project), 403);
    }

    /** @param  array<string, mixed>  $preview */
    private function ensureValid(array $preview): void
    {
        if ($preview['errors'] !== []) {
            throw ValidationException::withMessages(['file' => $preview['errors']]);
        }
    }

    /**
     * @param  Options  $options
     * @param  array<string, mixed>  $preview
     */
    private function newBatch(Project $project, User $user, UploadedFile $file, array $options, array $preview): ImportBatch
    {
        return ImportBatch::create([
            'team_id' => $project->team_id, 'project_id' => $project->id, 'user_id' => $user->id,
            'original_filename' => mb_substr(basename($file->getClientOriginalName()), 0, 255),
            'format' => $this->source->format($file), 'operation' => 'import', 'record_count' => 0,
            'file_size' => $file->getSize(), 'status' => 'pending',
            'metadata' => Arr::only($preview, ['key_stats', 'unique_keys', 'max_depth', 'has_nested', 'duplicate_uuids', 'destinations'])
                + ['options' => Arr::only($options, ['preserve_uuids', 'mapping', 'current_only'])],
        ]);
    }

    /**
     * @param  Options  $options
     * @param  array<string, Project>  $destinations
     */
    private function destination(Project $project, User $user, mixed $row, array $options, array &$destinations): Project
    {
        $uuid = $row['_project_uuid'] ?? null;
        if (($options['current_only'] ?? false) || $uuid === null || $uuid === $project->uuid) {
            return $project;
        }
        if (! is_string($uuid) || ! Str::isUuid($uuid)) {
            throw new InvalidArgumentException('شناسهٔ پروژهٔ مقصد معتبر نیست.');
        }
        if (! isset($destinations[$uuid])) {
            $target = Project::where('team_id', $project->team_id)->where('uuid', $uuid)->first();
            if (! $target || ! $user->can('view', $target) || ! $user->can('createRecord', $target)) {
                throw new InvalidArgumentException('پروژهٔ مقصد در دسترس نیست یا اجازهٔ ثبت نداری.');
            }
            $destinations[$uuid] = $target;
        }

        return $destinations[$uuid];
    }

    /**
     * @param  iterable<int, mixed>  $rows
     * @param  Options  $options
     * @return Preview
     */
    private function inspect(iterable $rows, ?Project $project, ?User $user, array $options, bool $includeRecords = false): array
    {
        if ($project) {
            $this->authorizeImport($user, $project);
        }
        $mapping = new RecordImportMapping($options['mapping'] ?? []);
        $destinations = $project ? [$project->uuid => $project] : [];
        $counts = $samples = $seen = $errors = $records = [];
        $total = $invalid = $duplicates = $depth = 0;
        foreach ($rows as $number => $row) {
            $total++;
            try {
                if ($row instanceof InvalidArgumentException) {
                    throw $row;
                }
                $target = $project && $user ? $this->destination($project, $user, $row, $options, $destinations) : null;
                $mapped = $mapping->map($row, $target);
            } catch (InvalidArgumentException $exception) {
                $invalid++;
                if (count($errors) < 30) {
                    $errors[] = "سطر {$number}: ".mb_substr($exception->getMessage(), 0, 300);
                }

                continue;
            }
            if ($includeRecords) {
                $records[] = $row;
            }
            if ($uuid = $mapped['uuid']) {
                $uuid = strtolower($uuid);
                $duplicates += (int) isset($seen[$uuid]);
                $seen[$uuid] = true;
            }
            foreach ($mapped['rows'] as $field) {
                $counts[$field['key']] = ($counts[$field['key']] ?? 0) + 1;
                $depth = max($depth, $field['depth']);
            }
            if (count($samples) < 5) {
                $sample = Arr::only($mapped, ['title', 'uuid']) + ['line' => $number, 'data' => []];
                foreach (array_slice($mapped['rows'], 0, 20) as $field) {
                    $sample['data'][] = ['key' => $field['key'], 'type' => $field['type'], 'value' => is_string($field['value']) ? Str::limit($field['value'], 150) : $field['value']];
                }
                $samples[] = $sample;
            }
        }
        if ($total === 0) {
            $errors[] = 'فایل هیچ رکوردی ندارد.';
        }
        arsort($counts);

        return compact('total', 'errors', 'samples') + [
            'invalid_count' => $invalid, 'valid_count' => $total - $invalid,
            'duplicate_uuids' => $duplicates, 'key_stats' => array_slice($counts, 0, 500, true),
            'unique_keys' => count($counts), 'max_depth' => $depth, 'has_nested' => $depth > 0,
            'sources' => array_values($mapping->sources), 'destinations' => array_column($destinations, 'id'),
        ] + ($includeRecords ? ['records' => $records] : []);
    }

    /** @param  iterable<int, mixed>  $rows */
    private function write(ImportBatch $batch, iterable $rows, Project $project, User $user): ImportBatch
    {
        $options = $batch->metadata['options'];
        $mapping = new RecordImportMapping($options['mapping'] ?? []);
        $destinations = [$project->uuid => $project];
        $count = 0;
        foreach ($rows as $number => $raw) {
            try {
                $target = $this->destination($project, $user, $raw, $options, $destinations);
                $row = $mapping->map($raw, $target);
            } catch (InvalidArgumentException $exception) {
                throw ValidationException::withMessages(['file' => "سطر {$number}: ".$exception->getMessage()]);
            }
            $uuid = ($options['preserve_uuids'] ?? true) ? $row['uuid'] : null;
            if ($uuid && Record::withTrashed()->where('uuid', $uuid)->exists()) {
                $uuid = null;
            }
            $record = Record::create([
                'uuid' => $uuid, 'title' => $row['title'], 'note' => $row['note'],
                'import_batch_id' => $batch->id, 'import_source' => 'file-import', 'created_by' => $user->id,
            ]);
            $record->projects()->attach($target->id, ['added_by' => $user->id]);
            $ids = [];
            foreach ($row['rows'] as $index => $field) {
                $value = $record->values()->make([
                    'key' => $field['key'], 'sort_order' => $index,
                    'parent_id' => isset($field['parent']) ? $ids[$field['parent']] : null,
                ]);
                $value->updateValue($field['value'], $field['type'], $field['result'] ?? null);
                $ids[$index] = $value->id;
            }
            $record->completeInitialHistory();
            $count++;
        }
        $batch->update(['record_count' => $count, 'status' => 'completed']);

        return $batch;
    }

    public function canRevert(ImportBatch $batch, User $user): bool
    {
        if ($batch->operation !== 'import' || $batch->status !== 'completed' || ! $batch->project || ! $user->can('view', $batch->project)) {
            return false;
        }
        $access = app(ProjectAccess::class);
        $eligible = true;
        $batch->records()->withTrashed()->with('projects')->chunkById(250, function ($records) use ($access, $batch, $user, &$eligible): bool {
            foreach ($records->groupBy(fn (Record $record) => $this->linkedProject($batch, $record)->id ?? 0) as $group) {
                $project = $this->linkedProject($batch, $group->first());
                if (! $project || ! $user->can('view', $project)) {
                    return $eligible = false;
                }
                $rights = $access->recordRights($user, $project, $group);
                foreach ($group as $record) {
                    if (! ($rights[$record->id]['delete'] ?? false)) {
                        return $eligible = false;
                    }
                }
            }

            return true;
        });

        return $eligible;
    }

    private function linkedProject(ImportBatch $batch, Record $record): ?Project
    {
        return $record->projects->where('team_id', $batch->team_id)->where('pivot.is_active', true)
            ->whereIn('id', $batch->metadata['destinations'] ?? [$batch->project_id])->first();
    }

    public function revert(ImportBatch $batch): int
    {
        return DB::transaction(function () use ($batch): int {
            $user = auth()->user();
            $batch = ImportBatch::where('operation', 'import')->lockForUpdate()->findOrFail($batch->id);
            abort_unless($batch->project && $user?->can('view', $batch->project), 403);
            if ($batch->status !== 'completed') {
                return 0;
            }
            $count = 0;
            foreach ($batch->records()->withTrashed()->with('projects')->lockForUpdate()->lazyById(200) as $record) {
                $project = $this->linkedProject($batch, $record);
                abort_unless($project && $user->can('view', $project) && $user->can('deleteRecord', [$project, $record]), 403);
                $record->forceDelete();
                $count++;
            }
            $batch->update(['status' => 'reverted', 'reverted_at' => now(), 'reverted_by' => $user->id]);

            return $count;
        });
    }
}
