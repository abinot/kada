<?php

namespace App\Services;

use App\Jobs\ExpireRecordExport;
use App\Jobs\ProcessRecordTransfer;
use App\Models\ImportBatch;
use App\Models\Project;
use App\Models\Record;
use App\Models\RecordValue;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** @phpstan-type Columns array<int, string|array{key: string, occurrence: int}> */
class RecordExporter
{
    /**
     * @param  Columns  $columns
     * @param  list<int|string>  $ids
     */
    public function queueProject(Project $project, string $format, array $columns = [], array $ids = []): ImportBatch
    {
        $user = auth()->user();
        abort_unless($user?->can('view', $project), 403);
        abort_unless(in_array($format, ['json', 'ndjson'], true), 422);
        $batch = ImportBatch::create([
            'operation' => 'export', 'project_id' => $project->id, 'team_id' => $project->team_id,
            'user_id' => $user->id, 'format' => $format, 'status' => 'pending',
            'original_filename' => 'project-'.$project->uuid.'-'.now()->format('Ymd-His').'.'.$format,
            'metadata' => compact('columns', 'ids'),
        ]);
        ProcessRecordTransfer::dispatch($batch->id)->afterCommit();

        return $batch;
    }

    public function runQueued(ImportBatch $batch, Project $project, User $user): void
    {
        abort_unless($user->can('view', $project) && $batch->user_id === $user->id && $batch->project_id === $project->id, 403);
        abort_unless($batch->operation === 'export' && in_array($batch->format, ['json', 'ndjson'], true), 422);
        $query = $project->activeRecords()->with('values');
        if ($ids = $batch->metadata['ids'] ?? []) {
            $query->whereIn('records.id', $ids);
        }
        $stream = tmpfile();
        if (! $stream) {
            throw new RuntimeException('ساخت فایل موقت ناموفق بود.');
        }
        $write = static function (string $bytes) use ($stream): void {
            if (fwrite($stream, $bytes) !== strlen($bytes)) {
                throw new RuntimeException('نوشتن خروجی ناموفق بود.');
            }
        };
        $count = 0;
        $json = $batch->format === 'json';
        try {
            if ($json) {
                $write('[');
            }
            foreach ($query->lazyById(200, 'records.id', 'id') as $record) {
                $row = $this->recordToArray($record, $batch->metadata['columns'] ?? []);
                $write(($json && $count ? ',' : '').json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).($json ? '' : "\n"));
                $count++;
            }
            if ($json) {
                $write(']');
            }
            $size = ftell($stream);
            rewind($stream);
            if (! Storage::disk('local')->put($batch->privatePath(), $stream, 'private')) {
                throw new RuntimeException('ذخیرهٔ خروجی ناموفق بود.');
            }
        } finally {
            fclose($stream);
        }
        $batch->update(['record_count' => $count, 'file_size' => $size, 'status' => 'completed']);
        ExpireRecordExport::dispatch($batch->uuid)->delay(now()->addDay()->addMinute());
    }

    private function validateFormat(string $format): void
    {
        abort_unless(in_array($format, ['json', 'ndjson', 'sqlite', 'csv', 'xlsx', 'zip'], true), 422);
    }

    /**
     * Export رکوردهای یک پروژه
     * فرمت‌ها: json | ndjson | sqlite | csv | xlsx | zip
     *
     * @param  Columns  $columns  اگر خالی باشد، همه‌ی کلیدها
     */
    public function exportProject(
        Project $project,
        array $columns = [],
        string $format = 'json',
    ): StreamedResponse|BinaryFileResponse {
        abort_unless(auth()->user()?->can('view', $project), 403);
        $this->validateFormat($format);
        $records = $project->activeRecords()->with('values')->get();

        return $this->exportRecords($records, $columns, $format, 'project-'.$project->uuid);
    }

    /**
     * Export کل تیم (workspace) - همه‌ی پروژه‌ها
     * ⚠️ CSV برای این سطح پشتیبانی نمی‌شود (فقط json | ndjson | sqlite)
     *
     * @param  Columns  $columns
     */
    public function exportTeam(
        Team $team,
        array $columns = [],
        string $format = 'json',
    ): StreamedResponse|BinaryFileResponse {
        if ($format === 'csv') {
            throw new \InvalidArgumentException(
                'CSV export is not supported at the workspace level. '.
                'Use exportProject() or exportSelection() instead.'
            );
        }

        $this->validateFormat($format);
        $user = auth()->user();
        abort_unless($user?->belongsToTeam($team), 403);
        $projects = Project::whereBelongsTo($team)->get()->filter(fn (Project $project): bool => $user->can('view', $project))->values();
        $projects->load('activeRecords.values');
        foreach ($projects as $project) {
            $project->setRelation('records', $project->activeRecords);
        }

        return $this->exportWorkspace($team, $projects, $columns, $format);
    }

    /**
     * خروجی انتخابی چندفرمتی در یک بسته ZIP
     *
     * @param  array<int, string>  $formats
     * @param  Collection<int, Record>  $records
     * @param  Columns  $columns
     */
    public function exportBundle(
        Collection $records,
        array $columns,
        array $formats,
        string $nameHint = 'export',
    ): BinaryFileResponse {
        $allowed = [
            'json' => 'JSON — آرایه‌ی آبجکت‌ها، خوانا برای انسان',
            'ndjson' => 'NDJSON — هر خط یک رکورد، مناسب ورود حجم بالا',
            'sqlite' => 'SQLite — دیتابیس مستقل و قابل بازکردن در هر ابزار',
            'csv' => 'CSV — صفحه‌گسترده با ستون‌های مسطح و سازگار با Excel',
            'xlsx' => 'XLSX — فایل اکسل واقعی با سرستون‌های خوانا',
        ];

        $formats = array_values(array_unique($formats));
        $formats = array_values(array_filter($formats, fn (string $format) => in_array($format, array_keys($allowed), true)));

        if ($formats === []) {
            throw new \InvalidArgumentException('حداقل یک فرمت خروجی معتبر انتخاب کن.');
        }

        $data = $records->map(fn (Record $record) => $this->recordToArray($record, $columns))->all();
        $entries = [];
        $readme = "بسته خروجی کادا\n";
        $readme .= 'تعداد رکوردها: '.count($data)."\n";
        $readme .= 'تاریخ خروجی: '.now()->toIso8601String()."\n\n";
        $readme .= "فرمت‌های انتخاب‌شده:\n";

        foreach ($formats as $format) {
            $readme .= '- '.$allowed[$format]."\n";

            if ($format === 'json') {
                $entries['data.json'] = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) ?: '[]';
            } elseif ($format === 'ndjson') {
                $ndjson = '';

                foreach ($data as $row) {
                    $ndjson .= json_encode($row, JSON_UNESCAPED_UNICODE)."\n";
                }

                $entries['data.ndjson'] = $ndjson;
            } elseif ($format === 'sqlite') {
                $entries['data.sqlite'] = $this->sqliteBytes($data);
            } elseif ($format === 'csv') {
                $entries['data.csv'] = $this->csvBytes($data);
            } elseif ($format === 'xlsx') {
                $xlsxTmp = $this->xlsxFile([
                    ['name' => 'رکوردها', 'rows' => $this->tabularRows($data)],
                ]);

                try {
                    $contents = file_get_contents($xlsxTmp);

                    if ($contents === false) {
                        throw new RuntimeException('ساخت فایل Excel ناموفق بود.');
                    }

                    $entries['data.xlsx'] = $contents;
                } finally {
                    @unlink($xlsxTmp);
                }
            }
        }

        $readme .= "\nفایل‌های موجود در بسته:\n";

        foreach (array_keys($entries) as $name) {
            $readme .= '- '.$name."\n";
        }

        $entries['README.txt'] = $readme;

        return $this->zipDownload(
            $entries,
            $nameHint.'-'.now()->format('Ymd-His').'.zip',
        );
    }

    /**
     * Export یک مجموعه‌ی دلخواه از رکوردها (مثلاً selected records)
     * فرمت‌ها: json | ndjson | sqlite | csv | xlsx | zip
     *
     * @param  Collection<int, Record>  $records
     * @param  Columns  $columns
     */
    public function exportSelection(
        Collection $records,
        array $columns = [],
        string $format = 'json',
        string $nameHint = 'selection',
    ): StreamedResponse|BinaryFileResponse {
        $this->validateFormat($format);

        return $this->exportRecords($records, $columns, $format, $nameHint);
    }

    // ================ Internal ================

    /**
     * @param  Collection<int, Record>  $records
     * @param  Columns  $columns
     */
    protected function exportRecords(
        Collection $records,
        array $columns,
        string $format,
        string $nameHint,
    ): StreamedResponse|BinaryFileResponse {
        $data = $records->map(fn (Record $r) => $this->recordToArray($r, $columns))->all();

        return $this->stream($data, $format, $nameHint);
    }

    /**
     * @param  Collection<int, Project>  $projects
     * @param  Columns  $columns
     */
    protected function exportWorkspace(
        Team $team,
        Collection $projects,
        array $columns,
        string $format,
    ): StreamedResponse|BinaryFileResponse {
        if ($format === 'sqlite') {
            return $this->exportWorkspaceSqlite($team, $projects);
        }

        if ($format === 'xlsx') {
            return $this->exportWorkspaceXlsx($team, $projects);
        }

        if ($format === 'zip') {
            return $this->exportWorkspaceZip($team, $projects);
        }

        $workspace = [
            '_meta' => [
                'exported_at' => now()->toIso8601String(),
                'team_uuid' => $team->uuid,
                'team_name' => $team->name,
                'projects_count' => $projects->count(),
                'total_records' => $projects->sum(fn ($p) => $p->records->count()),
            ],
            'projects' => $projects->map(fn (Project $p) => [
                'uuid' => $p->uuid,
                'name' => $p->name,
                'description' => $p->description,
                'created_at' => $p->created_at->toIso8601String(),
                'records' => $p->records->map(fn (Record $r) => $this->recordToArray($r, $columns))->all(),
            ])->all(),
        ];

        $filename = 'workspace-'.$team->uuid.'-'.now()->format('Ymd-His').'.'.$format;
        $payload = $format === 'ndjson'
            ? collect($workspace['projects'])->flatMap(fn ($p) => array_map(
                fn ($r) => array_merge($r, ['_project_uuid' => $p['uuid'], '_project_name' => $p['name']]),
                $p['records']
            ))->all()
            : $workspace;

        return response()->streamDownload(function () use ($payload, $format) {
            if ($format === 'ndjson') {
                foreach ($payload as $row) {
                    echo json_encode($row, JSON_UNESCAPED_UNICODE)."\n";
                }
            } else {
                echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            }
        }, $filename, [
            'Content-Type' => $format === 'ndjson' ? 'application/x-ndjson' : 'application/json',
        ]);
    }

    /**
     * @param  Columns  $columns
     * @return array<string, mixed>
     */
    protected function recordToArray(Record $record, array $columns): array
    {
        $data = $rows = $occurrences = $selected = [];
        $paths = [];
        foreach ($columns as $column) {
            if (is_array($column)) {
                $selected[$column['key']][$column['occurrence']] = true;
            } else {
                $paths[] = $column;
            }
        }
        $walk = function (RecordValue $node, ?int $parent = null) use (&$walk, &$rows): mixed {
            $position = count($rows);
            $rows[] = [
                'key' => $node->key, 'parent' => $parent,
                'type' => $node->value_type === 'attachment' ? 'string' : $node->value_type,
                'value' => $node->formValue(),
            ];
            $value = $node->typedValue();
            if ($node->children->isEmpty()) {
                return $value;
            }
            $nested = ['value' => $value];
            foreach ($node->children as $child) {
                $nested[$child->key] = $walk($child, $position);
            }

            return $nested;
        };
        $duplicates = [];
        foreach ($record->valueTree() as $root) {
            $key = $root->key;
            $occurrence = $occurrences[$key] ?? 0;
            $occurrences[$key] = $occurrence + 1;
            if ($columns !== [] && ! isset($selected[$key][$occurrence]) && ! in_array($key, $paths, true)) {
                continue;
            }
            $duplicates[$key][] = $walk($root);
        }
        foreach ($duplicates as $key => $values) {
            $data[$key] = count($values) > 1 ? $values : $values[0];
        }
        if ($paths !== []) {
            $data += $this->filterColumns($record->data, $paths);
        }

        $result = [
            'uuid' => $record->uuid,
            'title' => $record->title,
            'note' => $record->note,
            'created_at' => $record->created_at->toIso8601String(),
            'updated_at' => $record->updated_at->toIso8601String(),
            'data' => $data,
        ];
        if ($rows !== [] && ! array_filter($paths, fn (string $path): bool => str_contains($path, '.'))) {
            $result['rows'] = $rows;
        }

        return $result;
    }

    /**
     * فیلتر بازگشتی روی درخت مقادیر بر اساس لیست ستون‌ها
     * پشتیبانی از dot notation: "contact.phone"
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $columns
     * @return array<string, mixed>
     */
    protected function filterColumns(array $data, array $columns): array
    {
        $result = [];

        foreach ($columns as $column) {
            // اگر column شامل نقطه است، یعنی مسیر تودرتو
            if (str_contains($column, '.')) {
                $value = data_get($data, $column);
                if ($value !== null) {
                    data_set($result, $column, $value);
                }
            } else {
                // ستون سطح بالا — اگر آرایه است، کاملاً کپی کن
                if (array_key_exists($column, $data)) {
                    $result[$column] = $data[$column];
                }
            }
        }

        return $result;
    }

    /** @param  array<int, array<string, mixed>>  $data */
    protected function stream(array $data, string $format, string $nameHint): StreamedResponse|BinaryFileResponse
    {
        $filename = $nameHint.'-'.now()->format('Ymd-His').'.'.$format;

        if ($format === 'sqlite') {
            return $this->streamSqlite($data, $filename);
        }

        if ($format === 'csv') {
            return $this->streamCsv($data, $filename);
        }

        if ($format === 'xlsx') {
            return $this->streamXlsx($data, $filename);
        }

        if ($format === 'zip') {
            return $this->streamZip($data, $filename);
        }

        return response()->streamDownload(function () use ($data, $format) {
            if ($format === 'ndjson') {
                foreach ($data as $row) {
                    echo json_encode($row, JSON_UNESCAPED_UNICODE)."\n";
                }
            } else {
                echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            }
        }, $filename, [
            'Content-Type' => $format === 'ndjson' ? 'application/x-ndjson' : 'application/json',
        ]);
    }

    // ================ CSV ================

    /**
     * تولید CSV با flatten کردن داده‌های تودرتو (data.contact.phone و …)
     *
     * @param  array<int, array<string, mixed>>  $data
     */
    protected function streamCsv(array $data, string $filename): StreamedResponse
    {
        $columns = $this->collectCsvColumns($data);

        return response()->streamDownload(function () use ($data, $columns) {
            $handle = fopen('php://output', 'w');
            if (! $handle) {
                throw new RuntimeException('ساخت CSV ناموفق بود.');
            }

            // UTF-8 BOM برای نمایش صحیح فارسی در Excel
            fwrite($handle, "\xEF\xBB\xBF");

            // سرستون‌ها
            fputcsv($handle, $columns, escape: '');

            // ردیف‌های داده
            foreach ($data as $row) {
                $line = [];
                foreach ($columns as $column) {
                    $line[] = $this->csvValue(data_get($row, $column));
                }
                fputcsv($handle, $line, escape: '');
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * جمع‌آوری همه‌ی مسیرهای ستون‌ها از روی همه‌ی ردیف‌ها
     *
     * @param  array<int, array<string, mixed>>  $data
     * @return list<string>
     */
    protected function collectCsvColumns(array $data): array
    {
        $columns = [];

        foreach ($data as $row) {
            unset($row['rows']);
            $this->flattenRowKeys($row, '', $columns);
        }

        return array_keys($columns);
    }

    /**
     * flatten کردن کلیدها به صورت dot notation
     * آرایه‌های انجمنی (assoc) بازگشتی، لیست‌ها به‌عنوان مقدار نگه داشته می‌شوند
     *
     * @param  array<mixed>  $data
     * @param  array<string, bool>  $columns
     */
    protected function flattenRowKeys(array $data, string $prefix, array &$columns): void
    {
        foreach ($data as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;

            if (is_array($value) && ! array_is_list($value)) {
                $this->flattenRowKeys($value, $path, $columns);
            } else {
                $columns[$path] = true;
            }
        }
    }

    /**
     * تبدیل مقدار به رشته‌ی امن برای CSV
     * - null → خالی
     * - تاریخ → فرمت خوانا
     * - bool → 0/1
     * - آرایه/آبجکت → JSON
     * - محافظت در برابر CSV Injection
     */
    protected function csvValue(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_array($value) || is_object($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE) ?: '';
        }

        $string = (string) $value;

        // محافظت از CSV Injection برای مقادیری که با کاراکترهای خطرناک شروع می‌شوند
        // (به‌جز اعدادی که با - شروع می‌شوند)
        if (! is_numeric($string) && preg_match('/^(?:[\t\r\n]|\s*[=+@-])/u', $string)) {
            $string = "'".$string;
        }

        return $string;
    }

    // ================ XLSX & ZIP ================

    /**
     * @param  array<int, array<string, mixed>>  $data
     * @return array<int, array<int, string>>
     */
    protected function tabularRows(array $data): array
    {
        $columns = $this->collectCsvColumns($data);

        if ($columns === []) {
            return [];
        }

        $rows = [$columns];

        foreach ($data as $row) {
            $line = [];

            foreach ($columns as $column) {
                $line[] = $this->csvValue(data_get($row, $column));
            }

            $rows[] = $line;
        }

        return $rows;
    }

    /**
     * @param  array<int, array<string, mixed>>  $data
     */
    protected function streamXlsx(array $data, string $filename): BinaryFileResponse
    {
        $tmp = $this->xlsxFile([
            ['name' => 'رکوردها', 'rows' => $this->tabularRows($data)],
        ]);

        return response()->download($tmp, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    /**
     * @param  array<int, array<string, mixed>>  $data
     */
    protected function streamZip(array $data, string $filename): BinaryFileResponse
    {
        $xlsxTmp = $this->xlsxFile([
            ['name' => 'رکوردها', 'rows' => $this->tabularRows($data)],
        ]);

        try {
            $xlsxBytes = file_get_contents($xlsxTmp);

            if ($xlsxBytes === false) {
                throw new RuntimeException('ساخت فایل Excel برای بسته ZIP ناموفق بود.');
            }

            $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            $ndjson = '';

            foreach ($data as $row) {
                $ndjson .= json_encode($row, JSON_UNESCAPED_UNICODE)."\n";
            }

            return $this->zipDownload([
                'data.json' => $json ?: '[]',
                'data.ndjson' => $ndjson,
                'data.csv' => $this->csvBytes($data),
                'data.xlsx' => $xlsxBytes,
            ], $filename);
        } finally {
            @unlink($xlsxTmp);
        }
    }

    /** @param  Collection<int, Project>  $projects */
    protected function exportWorkspaceXlsx(Team $team, Collection $projects): BinaryFileResponse
    {
        $sheets = [];

        foreach ($projects as $project) {
            $recordsData = $project->records
                ->map(fn (Record $record) => $this->recordToArray($record, []))
                ->all();

            $sheets[] = [
                'name' => $project->name,
                'rows' => $this->tabularRows($recordsData),
            ];
        }

        if ($sheets === []) {
            $sheets[] = ['name' => 'پروژه‌ها', 'rows' => []];
        }

        $tmp = $this->xlsxFile($sheets);
        $filename = 'workspace-'.$team->uuid.'-'.now()->format('Ymd-His').'.xlsx';

        return response()->download($tmp, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    /** @param  Collection<int, Project>  $projects */
    protected function exportWorkspaceZip(Team $team, Collection $projects): BinaryFileResponse
    {
        $workspace = [
            '_meta' => [
                'exported_at' => now()->toIso8601String(),
                'team_uuid' => $team->uuid,
                'team_name' => $team->name,
                'projects_count' => $projects->count(),
                'total_records' => $projects->sum(fn ($project) => $project->records->count()),
            ],
            'projects' => $projects->map(fn (Project $project) => [
                'uuid' => $project->uuid,
                'name' => $project->name,
                'description' => $project->description,
                'created_at' => $project->created_at->toIso8601String(),
                'records' => $project->records
                    ->map(fn (Record $record) => $this->recordToArray($record, []))
                    ->all(),
            ])->all(),
        ];

        $ndjson = '';
        foreach ($projects as $project) {
            foreach ($project->records as $record) {
                $row = $this->recordToArray($record, []);
                $row['_project_uuid'] = $project->uuid;
                $row['_project_name'] = $project->name;
                $ndjson .= json_encode($row, JSON_UNESCAPED_UNICODE)."\n";
            }
        }

        $sheets = [];

        foreach ($projects as $project) {
            $recordsData = $project->records
                ->map(fn (Record $record) => $this->recordToArray($record, []))
                ->all();

            $sheets[] = [
                'name' => $project->name,
                'rows' => $this->tabularRows($recordsData),
            ];
        }

        if ($sheets === []) {
            $sheets[] = ['name' => 'پروژه‌ها', 'rows' => []];
        }

        $xlsxTmp = $this->xlsxFile($sheets);

        try {
            $xlsxBytes = file_get_contents($xlsxTmp);

            if ($xlsxBytes === false) {
                throw new RuntimeException('ساخت فایل Excel برای بسته ZIP ناموفق بود.');
            }

            return $this->zipDownload([
                'workspace.json' => json_encode($workspace, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) ?: '{}',
                'workspace.ndjson' => $ndjson,
                'workspace.xlsx' => $xlsxBytes,
            ], 'workspace-'.$team->uuid.'-'.now()->format('Ymd-His').'.zip');
        } finally {
            @unlink($xlsxTmp);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $data
     */
    protected function sqliteBytes(array $data): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'bundle_');
        $pdo = new \PDO('sqlite:'.$tmp);
        $pdo->exec('
            CREATE TABLE records (
                id INTEGER PRIMARY KEY,
                uuid TEXT UNIQUE,
                title TEXT,
                note TEXT,
                created_at TEXT,
                updated_at TEXT,
                data_json TEXT,
                fields_json TEXT
            );
        ');

        $stmt = $pdo->prepare('INSERT INTO records (uuid, title, note, created_at, updated_at, data_json, fields_json) VALUES (?,?,?,?,?,?,?)');
        $pdo->beginTransaction();

        foreach ($data as $row) {
            $stmt->execute([
                $row['uuid'],
                $row['title'],
                $row['note'],
                $row['created_at'],
                $row['updated_at'],
                json_encode($row['data'], JSON_UNESCAPED_UNICODE),
                isset($row['rows']) ? json_encode($row['rows'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : null,
            ]);
        }

        $pdo->commit();
        $pdo = null;

        $contents = file_get_contents($tmp);
        @unlink($tmp);

        if ($contents === false) {
            throw new RuntimeException('ساخت فایل SQLite برای بسته ZIP ناموفق بود.');
        }

        return $contents;
    }

    /**
     * @param  array<int, array{name: string, rows: array<int, array<int, string>>}>  $sheets
     */
    protected function xlsxFile(array $sheets): string
    {
        $sheets = array_values($sheets);

        if ($sheets === []) {
            $sheets = [['name' => 'Sheet1', 'rows' => []]];
        }

        $base = tempnam(sys_get_temp_dir(), 'xlsx_');

        if ($base === false) {
            throw new RuntimeException('ساخت فایل موقت Excel ناموفق بود.');
        }

        $path = $base.'.xlsx';
        @unlink($base);

        $zip = new \ZipArchive;

        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('باز کردن فایل Excel ناموفق بود.');
        }

        $count = count($sheets);
        $usedNames = [];

        $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';

        for ($i = 1; $i <= $count; $i++) {
            $contentTypes .= '<Override PartName="/xl/worksheets/sheet'.$i.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }

        $contentTypes .= '</Types>';

        $workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';

        $workbookRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';

        foreach ($sheets as $index => $sheet) {
            $number = $index + 1;
            $name = $this->uniqueSheetName($sheet['name'], $number, $usedNames);
            $usedNames[] = $name;

            $workbook .= '<sheet name="'.$this->xmlValue($name).'" sheetId="'.$number.'" r:id="rId'.$number.'"/>';
            $workbookRels .= '<Relationship Id="rId'.$number.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$number.'.xml"/>';

            $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';

            foreach ($sheet['rows'] as $rowIndex => $row) {
                $rowNumber = $rowIndex + 1;
                $xml .= '<row r="'.$rowNumber.'">';

                foreach ($row as $colIndex => $value) {
                    $ref = $this->columnLetter((int) $colIndex + 1).$rowNumber;
                    $style = $rowNumber === 1 ? ' s="1"' : '';
                    $xml .= '<c r="'.$ref.'" t="inlineStr"'.$style.'><is><t xml:space="preserve">'
                        .$this->xmlValue((string) $value).'</t></is></c>';
                }

                $xml .= '</row>';
            }

            $xml .= '</sheetData></worksheet>';

            if (! $zip->addFromString('xl/worksheets/sheet'.$number.'.xml', $xml)) {
                $zip->close();
                @unlink($path);

                throw new RuntimeException('نوشتن برگه Excel ناموفق بود.');
            }
        }

        $workbook .= '</sheets></workbook>';

        $workbookRels .= '<Relationship Id="rId'.($count + 1).'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>';

        $rootRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>';

        $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            .'<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs>'
            .'</styleSheet>';

        $zip->addFromString('[Content_Types].xml', $contentTypes);
        $zip->addFromString('_rels/.rels', $rootRels);
        $zip->addFromString('xl/workbook.xml', $workbook);
        $zip->addFromString('xl/_rels/workbook.xml.rels', $workbookRels);
        $zip->addFromString('xl/styles.xml', $styles);

        if (! $zip->close()) {
            @unlink($path);

            throw new RuntimeException('بسته‌بندی فایل Excel ناموفق بود.');
        }

        return $path;
    }

    /**
     * @param  array<string, string>  $entries
     */
    protected function zipDownload(array $entries, string $filename): BinaryFileResponse
    {
        $base = tempnam(sys_get_temp_dir(), 'zip_');

        if ($base === false) {
            throw new RuntimeException('ساخت فایل موقت ZIP ناموفق بود.');
        }

        $path = $base.'.zip';
        @unlink($base);

        $zip = new \ZipArchive;

        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('ساخت فایل ZIP ناموفق بود.');
        }

        foreach ($entries as $name => $contents) {
            $zip->addFromString($name, $contents);
        }

        if (! $zip->close()) {
            @unlink($path);

            throw new RuntimeException('بسته‌بندی ZIP ناموفق بود.');
        }

        return response()->download($path, $filename, [
            'Content-Type' => 'application/zip',
        ])->deleteFileAfterSend(true);
    }

    /**
     * @param  array<int, string>  $usedNames
     */
    protected function uniqueSheetName(string $name, int $fallback, array $usedNames): string
    {
        $name = preg_replace('/[\[\]\*:\?\/\\\\]/u', ' ', $name) ?? '';
        $name = trim($name);
        $name = $name === '' ? 'Sheet'.$fallback : $name;
        $name = mb_substr($name, 0, 31);
        $base = $name;
        $counter = 2;

        while (in_array($name, $usedNames, true)) {
            $suffix = ' ('.$counter.')';
            $name = mb_substr($base, 0, 31 - mb_strlen($suffix)).$suffix;
            $counter++;
        }

        return $name;
    }

    protected function columnLetter(int $number): string
    {
        $letters = '';

        while ($number > 0) {
            $number--;
            $letters = chr(65 + ($number % 26)).$letters;
            $number = intdiv($number, 26);
        }

        return $letters;
    }

    protected function xmlValue(string $value): string
    {
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value) ?? '';

        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /**
     * @param  array<int, array<string, mixed>>  $data
     */
    protected function csvBytes(array $data): string
    {
        $columns = $this->collectCsvColumns($data);
        $handle = fopen('php://temp', 'w+');

        if ($handle === false) {
            throw new RuntimeException('ساخت CSV ناموفق بود.');
        }

        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, $columns, escape: '');

        foreach ($data as $row) {
            $line = [];

            foreach ($columns as $column) {
                $line[] = $this->csvValue(data_get($row, $column));
            }

            fputcsv($handle, $line, escape: '');
        }

        rewind($handle);
        $contents = stream_get_contents($handle) ?: '';
        fclose($handle);

        return $contents;
    }

    // ================ SQLite (بدون تغییر) ================

    /** @param  array<int, array<string, mixed>>  $data */
    protected function streamSqlite(array $data, string $filename): BinaryFileResponse
    {
        $tmp = tempnam(sys_get_temp_dir(), 'exp_');
        $pdo = new \PDO('sqlite:'.$tmp);

        $pdo->exec('
            CREATE TABLE records (
                id INTEGER PRIMARY KEY,
                uuid TEXT UNIQUE,
                title TEXT,
                note TEXT,
                created_at TEXT,
                updated_at TEXT,
                data_json TEXT,
                fields_json TEXT
            );
            CREATE TABLE record_values (
                id INTEGER PRIMARY KEY,
                record_uuid TEXT,
                parent_uuid TEXT,
                key TEXT,
                value_type TEXT,
                value_string TEXT,
                value_text TEXT,
                value_number REAL,
                value_date TEXT,
                value_boolean INTEGER
            );
            CREATE INDEX idx_rv_record ON record_values(record_uuid);
            CREATE INDEX idx_rv_key ON record_values(key);
        ');

        $stmtR = $pdo->prepare('INSERT INTO records (uuid, title, note, created_at, updated_at, data_json, fields_json) VALUES (?,?,?,?,?,?,?)');
        $stmtV = $pdo->prepare('INSERT INTO record_values (record_uuid, parent_uuid, key, value_type, value_string, value_text, value_number, value_date, value_boolean) VALUES (?,?,?,?,?,?,?,?,?)');

        $pdo->beginTransaction();

        foreach ($data as $row) {
            $stmtR->execute([
                $row['uuid'],
                $row['title'],
                $row['note'],
                $row['created_at'],
                $row['updated_at'],
                json_encode($row['data'], JSON_UNESCAPED_UNICODE),
                isset($row['rows']) ? json_encode($row['rows'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : null,
            ]);
        }

        $pdo->commit();

        return response()->download($tmp, $filename)->deleteFileAfterSend(true);
    }

    /** @param  Collection<int, Project>  $projects */
    protected function exportWorkspaceSqlite(Team $team, Collection $projects): BinaryFileResponse
    {
        $filename = 'workspace-'.$team->uuid.'-'.now()->format('Ymd-His').'.sqlite';
        $tmp = tempnam(sys_get_temp_dir(), 'wsp_');

        $pdo = new \PDO('sqlite:'.$tmp);
        $pdo->exec('
            CREATE TABLE projects (
                uuid TEXT PRIMARY KEY,
                name TEXT,
                description TEXT,
                created_at TEXT
            );
            CREATE TABLE records (
                uuid TEXT PRIMARY KEY,
                project_uuid TEXT,
                title TEXT,
                note TEXT,
                created_at TEXT,
                updated_at TEXT,
                data_json TEXT,
                fields_json TEXT
            );
            CREATE TABLE record_values (
                record_uuid TEXT,
                key TEXT,
                value_type TEXT,
                value_string TEXT,
                value_text TEXT,
                value_number REAL,
                value_date TEXT,
                value_boolean INTEGER
            );
            CREATE INDEX idx_rv_record ON record_values(record_uuid);
        ');

        $stmtP = $pdo->prepare('INSERT INTO projects VALUES (?,?,?,?)');
        $stmtR = $pdo->prepare('INSERT INTO records VALUES (?,?,?,?,?,?,?,?)');
        $stmtV = $pdo->prepare('INSERT INTO record_values VALUES (?,?,?,?,?,?,?,?)');

        $pdo->beginTransaction();

        foreach ($projects as $project) {
            $stmtP->execute([
                $project->uuid,
                $project->name,
                $project->description,
                $project->created_at->toIso8601String(),
            ]);

            foreach ($project->records as $record) {
                $row = $this->recordToArray($record, []);
                $stmtR->execute([
                    $record->uuid,
                    $project->uuid,
                    $record->title,
                    $record->note,
                    $record->created_at->toIso8601String(),
                    $record->updated_at->toIso8601String(),
                    json_encode($row['data'], JSON_UNESCAPED_UNICODE),
                    isset($row['rows']) ? json_encode($row['rows'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : null,
                ]);

                foreach ($record->values as $v) {
                    $stmtV->execute([
                        $record->uuid,
                        $v->key,
                        $v->value_type,
                        $v->value_string,
                        $v->value_text,
                        $v->value_number,
                        $v->value_date?->toIso8601String(),
                        $v->value_boolean === null ? null : (int) $v->value_boolean,
                    ]);
                }
            }
        }

        $pdo->commit();

        return response()->download($tmp, $filename)->deleteFileAfterSend(true);
    }
}
