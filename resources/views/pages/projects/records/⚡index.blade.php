<?php

use App\Models\ImportBatch;
use App\Models\Project;
use App\Models\Record;
use App\Models\RecordValue;
use App\Services\RecordExporter;
use App\Services\RecordImporter;
use Flux\Flux;
use Livewire\Attributes\Computed;
use App\Support\TeamContext;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts.app')] #[Title('رکوردها')] class extends Component
{
    use WithPagination;

    public $team;
    public Project $project;

    // ---- جستجو ----
    #[Url]
    public string $search = '';

    #[Url]
    public string $searchMode = 'simple';

    // ---- مرتب‌سازی ----
    #[Url]
    public string $sortBy = 'created_at';

    #[Url]
    public string $sortDir = 'desc';

    #[Url]
    public string $sortType = 'auto';

    // ---- نما ----
    #[Url]
    public string $viewMode = 'table';

    #[Url]
    public bool $showTrash = false;

    // ---- صفحه‌بندی ----
    #[Url]
    public string $paginationMode = 'pages';

    #[Url]
    public int $perPage = 25;

    public int $infiniteLimit = 25;

    // ---- ستون‌ها ----
    #[Url(as: 'cols')]
    public array $selectedColumns = [];

    public array $availableKeys = [];
    public array $availableColumns = [];
    public string $columnSearch = '';

    // ---- انتخاب رکورد ----
    public array $selectedRecords = [];
    public bool $selectAll = false;

    // ---- انتخاب ستون برای export ----
    public array $selectedExportColumns = [];

    /** @var array<int, string> */
    public array $exportFormats = ['json', 'csv', 'xlsx'];

    // ---- فیلترها ----
    public array $filters = [];
    public bool $showFilterPanel = false;
    public string $newFilterKey = '';
    public string $newFilterOperator = 'contains';
    public string $newFilterValue = '';

    // ---- درخت ----
    public array $expandedRecords = [];

    // ---- ویرایش گروهی ----
    public bool $showBulkEditModal = false;
    public array $bulkEditRows = [];

    // ---- تایید حذف ----
    public bool $showDeleteModal = false;
    public ?int $pendingDeleteId = null;

    // ================= Lifecycle =================

    public function mount(Project $project): void
    {
        $this->team = TeamContext::resolve($project ?? null);
        abort_if(! $this->team, 403);
        abort_if($project->team_id !== $this->team->id, 404);

        $this->project = $project;

        $this->refreshColumns();

        $this->perPage = max(5, min(100, (int) $this->perPage));
        $this->infiniteLimit = $this->perPage;
        $this->paginationMode = in_array($this->paginationMode, ['pages', 'infinite'], true)
            ? $this->paginationMode
            : 'pages';

        if (empty($this->selectedColumns)) {
            $this->selectedColumns = array_slice(array_keys($this->availableColumns), 0, 10);
        } else {
            // سازگاری با لینک‌های قدیمی: نام کلید به همه‌ی ستون‌های همان کلید نگاشت می‌شود
            $normalized = [];

            foreach ($this->selectedColumns as $column) {
                $column = (string) $column;

                if (isset($this->availableColumns[$column])) {
                    $normalized[] = $column;
                    continue;
                }

                foreach ($this->availableColumns as $id => $definition) {
                    if ($definition['key'] === $column) {
                        $normalized[] = $id;
                    }
                }
            }

            $this->selectedColumns = array_values(array_unique($normalized));
        }
    }

    protected function refreshColumns(): void
    {
        $this->availableKeys = array_keys($this->project->keyFrequency(500));

        $definitions = [];
        foreach ($this->project->columnDefinitions(500) as $column) {
            $definitions[$column['id']] = $column;
        }

        $this->availableColumns = $definitions;
    }

    protected function resetListing(): void
    {
        $this->resetPage();
        $this->infiniteLimit = max(5, min(100, (int) $this->perPage));
        unset($this->records);
    }

    public function updatingSearch(): void { $this->resetListing(); }
    public function updatingSearchMode(): void { $this->resetListing(); }
    public function updatingSortBy(): void { $this->resetListing(); }
    public function updatingSortDir(): void { $this->resetListing(); }
    public function updatingShowTrash(): void { $this->resetListing(); $this->clearSelection(); }
    public function updatingFilters(): void { $this->resetListing(); }
    public function updatingPaginationMode(): void { $this->resetListing(); }
    public function updatingPerPage(): void { $this->resetListing(); }

    public function sort(string $column): void
    {
        if ($this->sortBy === $column) {
            $this->sortDir = $this->sortDir === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortBy = $column;
            $this->sortDir = 'asc';
        }

        $this->resetListing();
    }

    public function loadMore(): void
    {
        if ($this->paginationMode !== 'infinite') {
            return;
        }

        $this->infiniteLimit = max($this->infiniteLimit, (int) $this->perPage) + max(5, min(100, (int) $this->perPage));
        unset($this->records);
    }

    #[Computed]
    public function trashedCount(): int
    {
        return Record::onlyTrashed()
            ->whereHas('projects', fn ($q) => $q->where('projects.id', $this->project->id))
            ->count();
    }

    // ================= Records =================

    #[Computed]
    public function records()
    {
        $perPage = max(5, min(100, (int) $this->perPage));

        $limit = $this->paginationMode === 'infinite'
            ? max($perPage, (int) $this->infiniteLimit)
            : $perPage;

        return $this->buildQuery()->paginate($limit);
    }

    #[Computed]
    public function hasMoreRecords(): bool
    {
        return $this->paginationMode === 'infinite' && $this->records->hasMorePages();
    }

    protected function buildQuery()
    {
        $query = $this->project->records()
            ->with(['values.children', 'values.descendants']);

        if ($this->showTrash) {
            $query->withTrashed()->onlyTrashed();
        }

        if ($this->search !== '') {
            $this->applySearch($query);
        }

        foreach ($this->filters as $filter) {
            $this->applyFilter($query, $filter);
        }

        $this->applySorting($query);

        return $query;
    }

    protected function applySearch($query): void
    {
        $search = trim($this->search);

        if ($this->searchMode === 'simple') {
            $term = '%'.$search.'%';
            $query->where(function ($q) use ($term) {
                $q->where('records.title', 'like', $term)
                  ->orWhere('records.note', 'like', $term)
                  ->orWhereHas('values', function ($q) use ($term) {
                      $q->where('value_string', 'like', $term)
                        ->orWhere('value_text', 'like', $term);
                  });
            });
            return;
        }

        $terms = preg_split('/\s+/', $search);

        foreach ($terms as $term) {
            if ($term === '') continue;

            if (str_contains($term, ':')) {
                [$key, $val] = explode(':', $term, 2);
                $query->whereHas('values', function ($q) use ($key, $val) {
                    $q->where('key', 'like', '%'.$key.'%')
                      ->where(function ($q) use ($val) {
                          $q->where('value_string', 'like', '%'.$val.'%')
                            ->orWhere('value_text', 'like', '%'.$val.'%');
                      });
                });
            } else {
                $like = '%'.$term.'%';
                $query->where(function ($q) use ($like) {
                    $q->where('records.title', 'like', $like)
                      ->orWhere('records.note', 'like', $like)
                      ->orWhereHas('values', function ($q) use ($like) {
                          $q->where('value_string', 'like', $like)
                            ->orWhere('value_text', 'like', $like);
                      });
                });
            }
        }
    }

    protected function applyFilter($query, array $filter): void
    {
        $key = $filter['key'] ?? null;
        $op = $filter['operator'] ?? 'contains';
        $value = $filter['value'] ?? null;

        if (! $key || $value === null || $value === '') return;

        $query->whereHas('values', function ($q) use ($key, $op, $value) {
            $q->where('key', $key);

            match ($op) {
                'contains' => $q->where(fn ($q) => $q
                    ->where('value_string', 'like', '%'.$value.'%')
                    ->orWhere('value_text', 'like', '%'.$value.'%')),

                'equals' => $q->where(fn ($q) => $q
                    ->where('value_string', $value)
                    ->orWhere('value_text', $value)
                    ->orWhere('value_number', $value)),

                'gt' => $q->where('value_number', '>', $value),
                'gte' => $q->where('value_number', '>=', $value),
                'lt' => $q->where('value_number', '<', $value),
                'lte' => $q->where('value_number', '<=', $value),

                'empty' => $q->whereNull('value_string')
                    ->whereNull('value_number')
                    ->whereNull('value_text'),

                'not_empty' => $q->where(fn ($q) => $q
                    ->whereNotNull('value_string')
                    ->orWhereNotNull('value_number')
                    ->orWhereNotNull('value_text')),

                default => null,
            };
        });
    }

    protected function applySorting($query): void
    {
        $dir = $this->sortDir === 'asc' ? 'asc' : 'desc';

        if (in_array($this->sortBy, ['id', 'title', 'created_at', 'updated_at'])) {
            $col = $this->sortBy === 'id' ? 'records.id' : 'records.'.$this->sortBy;
            $query->orderBy($col, $dir);
            return;
        }

        $key = $this->sortBy;
        $occurrence = 0;

        if (preg_match('/^rv-(\d+)$/', (string) $this->sortBy, $matches) === 1) {
            $column = $this->availableColumns[$this->sortBy] ?? null;

            if (! $column) {
                $value = RecordValue::query()->core()->whereKey((int) $matches[1])->first(['key']);
                $key = (string) ($value?->key ?? 'created_at');
                $occurrence = 0;

                if ($key === 'created_at') {
                    $query->orderBy('records.created_at', $dir);

                    return;
                }
            } else {
                $key = $column['key'];
                $occurrence = (int) $column['occurrence'];
            }
        }

        $valueExpr = $this->sortType === 'numeric'
            ? 'CAST(COALESCE(sort_rv.value_number, sort_rv.value_string, sort_rv.value_text) AS DECIMAL(30,10))'
            : 'COALESCE(sort_rv.value_string, sort_rv.value_text)';

        $offset = max(0, $occurrence);
        $offsetSql = $offset > 0 ? ' OFFSET '.$offset : '';

        $query->orderByRaw(
            "(SELECT {$valueExpr} FROM record_values AS sort_rv WHERE sort_rv.record_id = records.id AND sort_rv.key = ? AND sort_rv.parent_id IS NULL AND sort_rv.plugin_slug IS NULL ORDER BY sort_rv.sort_order ASC, sort_rv.id ASC LIMIT 1{$offsetSql}) {$dir}",
            [$key]
        );
        $query->orderBy('records.id', $dir);
    }

    // ================= Columns =================

    public function toggleColumn(string $columnId): void
    {
        $ids = [];

        if (isset($this->availableColumns[$columnId])) {
            $ids = [$columnId];
        } else {
            // پشتیبانی از نام کلید قدیمی: همه‌ی ستون‌های آن کلید
            foreach ($this->availableColumns as $id => $definition) {
                if ($definition['key'] === $columnId) {
                    $ids[] = $id;
                }
            }
        }

        if ($ids === []) {
            return;
        }

        $allSelected = count(array_intersect($ids, $this->selectedColumns)) === count($ids);

        if ($allSelected) {
            $this->selectedColumns = array_values(
                array_diff($this->selectedColumns, $ids)
            );
        } else {
            $this->selectedColumns = array_values(array_unique(
                array_merge($this->selectedColumns, $ids)
            ));
        }

        unset($this->records);
    }

    public function selectTopColumns(int $n = 10): void
    {
        $this->selectedColumns = array_slice(array_keys($this->availableColumns), 0, max(1, $n));
        unset($this->records);
    }

    public function clearColumns(): void
    {
        $this->selectedColumns = [];
        unset($this->records);
    }

    #[Computed]
    public function filteredAvailableColumns(): array
    {
        $search = mb_strtolower(trim($this->columnSearch));

        if ($search === '') {
            return $this->availableColumns;
        }

        return array_filter($this->availableColumns, function (array $column) use ($search): bool {
            return str_contains(mb_strtolower($column['key']), $search)
                || str_contains(mb_strtolower($column['short']), $search);
        });
    }

    #[Computed]
    public function filteredAvailableKeys(): array
    {
        if ($this->columnSearch === '') {
            return $this->availableKeys;
        }
        $s = strtolower($this->columnSearch);
        return array_values(array_filter(
            $this->availableKeys,
            fn ($k) => str_contains(strtolower($k), $s)
        ));
    }

    /**
     * ستون‌های انتخابی به ترتیب انتخاب، با هویت record_value.
     *
     * @return array<int, array{id: string, key: string, occurrence: int, record_value_id: int, short: string, count: int}>
     */
    #[Computed]
    public function selectedColumnDefinitions(): array
    {
        $definitions = [];
        $seen = [];

        foreach ($this->selectedColumns as $column) {
            $column = (string) $column;

            if (isset($this->availableColumns[$column])) {
                if (! isset($seen[$column])) {
                    $definitions[] = $this->availableColumns[$column];
                    $seen[$column] = true;
                }

                continue;
            }

            foreach ($this->availableColumns as $id => $definition) {
                if ($definition['key'] === $column && ! isset($seen[$id])) {
                    $definitions[] = $definition;
                    $seen[$id] = true;
                }
            }
        }

        return $definitions;
    }

    /**
     * @param  array<int, string>  $columns
     * @return array<int, string>
     */
    protected function exporterColumns(array $columns): array
    {
        $keys = [];

        foreach ($columns as $column) {
            $column = (string) $column;

            if (isset($this->availableColumns[$column])) {
                $keys[] = $this->availableColumns[$column]['key'];
                continue;
            }

            if (str_starts_with($column, 'rv-')) {
                $value = RecordValue::query()->core()->whereKey((int) substr($column, 3))->first(['key']);

                if ($value) {
                    $keys[] = (string) $value->key;
                }

                continue;
            }

            $keys[] = $column;
        }

        return array_values(array_unique($keys));
    }

    /**
     * @return array<int, string>
     */
    protected function chosenExportColumns(): array
    {
        $columns = ! empty($this->selectedExportColumns)
            ? $this->selectedExportColumns
            : $this->selectedColumns;

        return $this->exporterColumns($columns);
    }

    // ================= Selection =================

    public function updatedSelectAll($value): void
    {
        if ($value) {
            $this->selectedRecords = $this->records->pluck('id')
                ->map(fn ($id) => (string) $id)->all();
        } else {
            $this->clearSelection();
        }
    }

    public function toggleRecordSelection(int $recordId): void
    {
        $id = (string) $recordId;
        if (in_array($id, $this->selectedRecords)) {
            $this->selectedRecords = array_values(
                array_diff($this->selectedRecords, [$id])
            );
        } else {
            $this->selectedRecords[] = $id;
        }
        $this->selectAll = false;
    }

    public function clearSelection(): void
    {
        $this->selectedRecords = [];
        $this->selectAll = false;
    }

    // ================= Column export selection =================

    public function toggleColumnSelection(string $key): void
    {
        if (in_array($key, $this->selectedExportColumns)) {
            $this->selectedExportColumns = array_values(
                array_diff($this->selectedExportColumns, [$key])
            );
        } else {
            $this->selectedExportColumns[] = $key;
        }
    }

    public function clearExportColumns(): void
    {
        $this->selectedExportColumns = [];
    }

    // ================= Bulk actions =================

    public function openDeleteModal(?int $recordId = null): void
    {
        $this->pendingDeleteId = $recordId;
        $this->showDeleteModal = true;
    }

    public function confirmDelete(): void
    {
        if ($this->pendingDeleteId !== null) {
            $this->deleteRecord($this->pendingDeleteId);
        } else {
            $this->bulkDelete();
        }

        $this->showDeleteModal = false;
        $this->pendingDeleteId = null;
    }

    public function deleteRecord(int $recordId): void
    {
        $record = $this->project->records()->whereKey($recordId)->first();
        if (! $record) return;

        $record->delete();

        $this->selectedRecords = array_values(
            array_diff($this->selectedRecords, [(string) $recordId])
        );
        unset($this->records);
        Flux::toast(variant: 'success', text: 'رکورد به سطل آشغال رفت.');
    }

    public function restoreRecord(int $recordId): void
    {
        $record = Record::onlyTrashed()
            ->whereKey($recordId)
            ->whereHas('projects', fn ($q) => $q->where('projects.id', $this->project->id))
            ->first();
        if (! $record) return;

        $record->restore();
        unset($this->records);
        Flux::toast(variant: 'success', text: 'رکورد بازیابی شد.');
    }

    public function bulkDelete(): void
    {
        if (empty($this->selectedRecords)) return;

        $records = $this->project->records()
            ->whereIn('records.id', $this->selectedRecords)
            ->get();

        $count = 0;
        foreach ($records as $record) {
            $record->delete();
            $count++;
        }

        $this->clearSelection();
        unset($this->records);
        Flux::toast(variant: 'success', text: "{$count} رکورد به سطل آشغال رفت.");
    }

    public function bulkRestore(): void
    {
        if (empty($this->selectedRecords)) return;

        $records = Record::onlyTrashed()
            ->whereIn('records.id', $this->selectedRecords)
            ->whereHas('projects', fn ($q) => $q->where('projects.id', $this->project->id))
            ->get();

        $count = 0;
        foreach ($records as $record) {
            $record->restore();
            $count++;
        }

        $this->clearSelection();
        unset($this->records);
        Flux::toast(variant: 'success', text: "{$count} رکورد بازیابی شد.");
    }

    public function bulkForceDelete(): void
    {
        if (empty($this->selectedRecords)) return;

        $records = Record::onlyTrashed()
            ->whereIn('records.id', $this->selectedRecords)
            ->whereHas('projects', fn ($q) => $q->where('projects.id', $this->project->id))
            ->get();

        $count = 0;
        foreach ($records as $record) {
            $record->forceDelete();
            $count++;
        }

        $this->clearSelection();
        unset($this->records);
        Flux::toast(variant: 'success', text: "{$count} رکورد برای همیشه حذف شد.");
    }

    public function openBulkEdit(): void
    {
        if (empty($this->selectedRecords)) return;
        $this->bulkEditRows = [['key' => '', 'value' => '', 'type' => 'string']];
        $this->showBulkEditModal = true;
    }

    public function addBulkEditRow(): void
    {
        $this->bulkEditRows[] = ['key' => '', 'value' => '', 'type' => 'string'];
    }

    public function removeBulkEditRow(int $i): void
    {
        unset($this->bulkEditRows[$i]);
        $this->bulkEditRows = array_values($this->bulkEditRows);
    }

    public function applyBulkEdit(): void
    {
        foreach ($this->selectedRecords as $id) {
            $record = $this->project->records()->whereKey($id)->first();
            if (! $record) continue;

            $before = $record->historySnapshot();
            $changed = false;

            foreach ($this->bulkEditRows as $row) {
                $key = trim((string) ($row['key'] ?? ''));
                if ($key === '') continue;

                $rawValue = $row['value'] ?? null;
                if ($rawValue === '' || $rawValue === null) {
                    $record->setValue($key, null);
                    $changed = true;
                    continue;
                }

                $value = match ($row['type'] ?? 'string') {
                    'integer' => (int) $rawValue,
                    'decimal' => (float) $rawValue,
                    'boolean' => filter_var($rawValue, FILTER_VALIDATE_BOOLEAN),
                    default => $rawValue,
                };

                $record->setValue($key, $value);
                $changed = true;
            }

            if ($changed) {
                $record->logChanges($before, 'bulk_updated');
            }
        }

        $this->showBulkEditModal = false;
        $this->bulkEditRows = [];
        $this->clearSelection();
        unset($this->records);

        Flux::toast(variant: 'success', text: 'ویرایش گروهی اعمال شد.');
    }

    // ================= Filters =================

    public function addFilter(): void
    {
        if (! $this->newFilterKey) return;

        $this->filters[] = [
            'key' => $this->newFilterKey,
            'operator' => $this->newFilterOperator,
            'value' => $this->newFilterValue,
        ];

        $this->newFilterKey = '';
        $this->newFilterValue = '';
        $this->newFilterOperator = 'contains';

        $this->resetListing();
    }

    public function removeFilter(int $i): void
    {
        unset($this->filters[$i]);
        $this->filters = array_values($this->filters);
        $this->resetListing();
    }

    public function clearFilters(): void
    {
        $this->filters = [];
        $this->resetListing();
    }

    // ================= Tree view =================

    public function toggleRecordExpansion(int $recordId): void
    {
        if (in_array($recordId, $this->expandedRecords)) {
            $this->expandedRecords = array_values(
                array_diff($this->expandedRecords, [$recordId])
            );
        } else {
            $this->expandedRecords[] = $recordId;
        }
    }

// ================= Export =================

public function exportProject(string $format = 'json')
{
    $columns = $this->chosenExportColumns();

    return app(RecordExporter::class)->exportProject(
        $this->project,
        $columns,
        $format,
    );
}

public function exportSelected(string $format = 'json')
{
    // CSV فقط برای رکوردهای انتخاب‌شده مجاز است
    if ($format === 'csv' && empty($this->selectedRecords)) {
        Flux::toast(
            variant: 'danger',
            text: 'برای خروجی CSV ابتدا رکوردها را انتخاب کنید.'
        );
        return null;
    }

    $columns = $this->chosenExportColumns();

    if (! empty($this->selectedRecords)) {
        $records = $this->project->records()
            ->whereIn('records.id', $this->selectedRecords)
            ->with('values')
            ->get();

        return app(RecordExporter::class)->exportSelection(
            $records,
            $columns,
            $format,
            'selected-'.$this->project->uuid,
        );
    }

    return app(RecordExporter::class)->exportProject(
        $this->project,
        $columns,
        $format,
    );
}

public function exportProjectBundle()
{
    $formats = array_values(array_filter(
        $this->exportFormats,
        fn ($format) => is_string($format) && in_array($format, ['json', 'ndjson', 'sqlite', 'csv', 'xlsx'], true),
    ));

    if ($formats === []) {
        Flux::toast(variant: 'danger', text: 'حداقل یک فرمت برای خروجی انتخاب کن.');
        return null;
    }

    $columns = $this->chosenExportColumns();

    $records = $this->project->records()->with('values')->get();

    return app(RecordExporter::class)->exportBundle(
        $records,
        $columns,
        $formats,
        'project-'.$this->project->uuid,
    );
}

public function exportSelectedBundle()
{
    $formats = array_values(array_filter(
        $this->exportFormats,
        fn ($format) => is_string($format) && in_array($format, ['json', 'ndjson', 'sqlite', 'csv', 'xlsx'], true),
    ));

    if ($formats === []) {
        Flux::toast(variant: 'danger', text: 'حداقل یک فرمت برای خروجی انتخاب کن.');
        return null;
    }

    $columns = $this->chosenExportColumns();

    if (! empty($this->selectedRecords)) {
        $records = $this->project->records()
            ->whereIn('records.id', $this->selectedRecords)
            ->with('values')
            ->get();

        return app(RecordExporter::class)->exportBundle(
            $records,
            $columns,
            $formats,
            'selected-'.$this->project->uuid,
        );
    }

    return app(RecordExporter::class)->exportBundle(
        $this->project->records()->with('values')->get(),
        $columns,
        $formats,
        'project-'.$this->project->uuid,
    );
}

public function exportWorkspace(string $format = 'json')
{
    // CSV در سطح workspace پشتیبانی نمی‌شود
    if ($format === 'csv') {
        Flux::toast(
            variant: 'danger',
            text: 'خروجی CSV برای کل میزکار پشتیبانی نمی‌شود. از JSON، NDJSON یا SQLite استفاده کنید.'
        );
        return null;
    }

    return app(RecordExporter::class)->exportTeam(
        $this->team,
        [],
        $format,
    );
}

// ================= Import batches =================

#[Computed]
public function importBatches()
{
    return ImportBatch::where('project_id', $this->project->id)
        ->with('user')
        ->orderByDesc('created_at')
        ->limit(10)
        ->get();
}

public function revertBatch(int $batchId): void
{
    $batch = ImportBatch::where('project_id', $this->project->id)
        ->whereKey($batchId)
        ->firstOrFail();

    $count = app(RecordImporter::class)->revert($batch);

    unset($this->records, $this->importBatches);
    Flux::toast(variant: 'success', text: "{$count} رکورد برگردانده شد.");
}
};
?>

<div class="p-3 sm:p-4 md:p-6 space-y-3 md:space-y-4">
    {{-- ============ HEADER ============ --}}


      {{-- ============ PROJECT STATS ============ --}}
    <div class="grid grid-cols-2 lg:grid-cols-5 gap-3 md:gap-4">
        <flux:card>
            <flux:text class="text-sm text-neutral-500">کل رکوردها</flux:text>
            <flux:heading size="lg" class="mt-1">{{ $project->records()->count() }}</flux:heading>
        </flux:card>

        <flux:card>
            <flux:text class="text-sm text-neutral-500">در سطل آشغال</flux:text>
            <flux:heading size="lg" class="mt-1">{{ $this->trashedCount }}</flux:heading>
        </flux:card>

        <flux:card>
            <flux:text class="text-sm text-neutral-500">کلیدهای یکتا</flux:text>
            <flux:heading size="lg" class="mt-1">{{ count($availableKeys) }}</flux:heading>
        </flux:card>

        <flux:card>
            <flux:text class="text-sm text-neutral-500">آخرین به‌روزرسانی</flux:text>
            <flux:heading size="lg" class="mt-1 text-sm">{{ $project->updated_at->diffForHumans() }}</flux:heading>
        </flux:card>

        <flux:card>
            <flux:text class="text-sm text-neutral-500">ساخته‌شده</flux:text>
            <flux:heading size="lg" class="mt-1 text-sm">{{ $project->created_at->diffForHumans() }}</flux:heading>
        </flux:card>
    </div>


    <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4">
        <div>
            <flux:heading size="xl">
                @if ($showTrash) سطل آشغال @else رکوردها @endif
            </flux:heading>
            <flux:subheading>{{ $this->records->total() }} رکورد در «{{ $project->name }}»</flux:subheading>
        </div>

        <div class="flex gap-2 flex-wrap">
            <flux:button
                :href="route('projects.show', ['current_team' => $team, 'project' => $project])"
                variant="ghost"
                icon="arrow-right"
                wire:navigate
            >
                بازگشت
            </flux:button>

            @unless ($showTrash)
                <flux:button
                    :href="route('projects.records.create', ['current_team' => $team, 'project' => $project])"
                    icon="plus"
                    variant="primary"
                    wire:navigate
                >
                    رکورد جدید
                </flux:button>
            @endunless
        </div>
    </div>

    {{-- ============ TOOLBAR ============ --}}
    <flux:card class="p-3">
        <div class="flex flex-wrap items-center gap-2">
            {{-- View mode --}}
            <div class="flex rounded-md border border-zinc-200 dark:border-zinc-700">
                <button
                    type="button"
                    wire:click="$set('viewMode', 'table')"
                    aria-pressed="{{ $viewMode === 'table' ? 'true' : 'false' }}"
                    class="px-3 py-2 sm:py-1.5 text-sm rounded-s-md {{ $viewMode === 'table' ? 'bg-zinc-200 dark:bg-zinc-600 font-medium' : '' }}"
                >جدول</button>
                <button
                    type="button"
                    wire:click="$set('viewMode', 'tree')"
                    aria-pressed="{{ $viewMode === 'tree' ? 'true' : 'false' }}"
                    class="px-3 py-2 sm:py-1.5 text-sm rounded-e-md border-s border-zinc-200 dark:border-zinc-700 {{ $viewMode === 'tree' ? 'bg-zinc-200 dark:bg-zinc-600 font-medium' : '' }}"
                >درخت</button>
            </div>

            <flux:separator vertical class="h-6" />

            {{-- Trash toggle --}}
            <button
                type="button"
                wire:click="$toggle('showTrash')"
                aria-pressed="{{ $showTrash ? 'true' : 'false' }}"
                class="flex items-center gap-1.5 px-3 py-2 sm:py-1.5 text-sm rounded-md border {{ $showTrash ? 'bg-red-50 dark:bg-red-900/20 border-red-300 dark:border-red-700 text-red-700 dark:text-red-300' : 'border-zinc-200 dark:border-zinc-700' }}"
            >
                <flux:icon name="trash" class="size-4" />
                سطل آشغال
            </button>

            <flux:separator vertical class="h-6" />

            {{-- Pagination mode --}}
            <div class="flex rounded-md border border-zinc-200 dark:border-zinc-700">
                <button
                    type="button"
                    wire:click="$set('paginationMode', 'pages')"
                    aria-pressed="{{ $paginationMode === 'pages' ? 'true' : 'false' }}"
                    class="px-3 py-2 sm:py-1.5 text-sm rounded-s-md {{ $paginationMode === 'pages' ? 'bg-zinc-200 dark:bg-zinc-600 font-medium' : '' }}"
                >صفحه‌بندی</button>
                <button
                    type="button"
                    wire:click="$set('paginationMode', 'infinite')"
                    aria-pressed="{{ $paginationMode === 'infinite' ? 'true' : 'false' }}"
                    class="px-3 py-2 sm:py-1.5 text-sm rounded-e-md border-s border-zinc-200 dark:border-zinc-700 {{ $paginationMode === 'infinite' ? 'bg-zinc-200 dark:bg-zinc-600 font-medium' : '' }}"
                >اسکرول بی‌نهایت</button>
            </div>

            {{-- Column picker --}}
            <flux:modal.trigger name="column-picker">
                <button type="button" class="flex items-center gap-1.5 px-3 py-2 sm:py-1.5 text-sm rounded-md border border-zinc-200 dark:border-zinc-700">
                    <flux:icon name="view-columns" class="size-4" />
                    ستون‌ها ({{ count($selectedColumns) }})
                </button>
            </flux:modal.trigger>

            {{-- Filter --}}
            <button
                type="button"
                wire:click="$toggle('showFilterPanel')"
                aria-expanded="{{ $showFilterPanel ? 'true' : 'false' }}"
                class="flex items-center gap-1.5 px-3 py-2 sm:py-1.5 text-sm rounded-md border {{ !empty($filters) ? 'bg-zinc-100 dark:bg-zinc-800 border-zinc-300 dark:border-zinc-600 text-zinc-700 dark:text-zinc-200' : 'border-zinc-200 dark:border-zinc-700' }}"
            >
                <flux:icon name="funnel" class="size-4" />
                فیلترها
                @if (!empty($filters))
                    <span class="rounded-full bg-zinc-600 text-white text-xs px-1.5">{{ count($filters) }}</span>
                @endif
            </button>

            <flux:spacer />

            {{-- Import --}}
            <flux:button
                :href="route('projects.records.import', ['current_team' => $team, 'project' => $project])"
                size="sm"
                variant="outline"
                icon="cloud-arrow-up"
                wire:navigate
            >
                ورود داده
            </flux:button>

            {{-- Export --}}
            <flux:modal.trigger name="export-modal">
                <button type="button" class="flex items-center gap-1.5 px-3 py-2 sm:py-1.5 text-sm rounded-md border border-zinc-200 dark:border-zinc-700">
                    <flux:icon name="arrow-down-tray" class="size-4" />
                    خروجی
                </button>
            </flux:modal.trigger>
        </div>
    </flux:card>

    {{-- ============ SEARCH ============ --}}
    <flux:card class="p-3">
        <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
            <flux:input
                wire:model.live.debounce.400ms="search"
                placeholder="{{ $searchMode === 'advanced' ? 'مثال: name:علی phone:0912' : 'جستجو در رکوردها...' }}"
                icon="magnifying-glass"
                class="flex-1"
                aria-label="جستجو در رکوردها"
            />

            <button
                type="button"
                wire:click="$set('searchMode', '{{ $searchMode === 'simple' ? 'advanced' : 'simple' }}')"
                class="px-3 py-2 sm:py-1.5 text-sm rounded-md border shrink-0 {{ $searchMode === 'advanced' ? 'bg-zinc-100 dark:bg-zinc-800 border-zinc-300 dark:border-zinc-600 text-zinc-800 dark:text-zinc-100 font-medium' : 'border-zinc-200 dark:border-zinc-700' }}"
            >
                {{ $searchMode === 'advanced' ? 'جستجوی پیشرفته' : 'جستجوی ساده' }}
            </button>
        </div>

        @if ($searchMode === 'advanced')
            <flux:text class="text-xs text-neutral-500 mt-2">
                پشتیبانی از <code class="px-1 bg-neutral-100 dark:bg-neutral-800 rounded">key:value</code> — چند عبارت با فاصله = AND.
            </flux:text>
        @endif
    </flux:card>

    {{-- ============ FILTER PANEL ============ --}}
    @if ($showFilterPanel)
        <flux:card class="p-4 space-y-3">
            <flux:heading size="sm">فیلترها</flux:heading>

            @foreach ($filters as $i => $filter)
                <div class="flex flex-wrap gap-2 items-center p-2 bg-zinc-50 dark:bg-zinc-800 rounded-md" wire:key="filter-{{ $i }}">
                    <code class="text-xs px-2 py-1 bg-white dark:bg-zinc-900 rounded">{{ $filter['key'] }}</code>
                    <span class="text-xs text-neutral-500">
                        {{ match($filter['operator']) {
                            'contains' => 'شامل',
                            'equals' => 'برابر با',
                            'gt' => 'بزرگتر از',
                            'gte' => 'بزرگتر یا مساوی',
                            'lt' => 'کوچکتر از',
                            'lte' => 'کوچکتر یا مساوی',
                            'empty' => 'خالی',
                            'not_empty' => 'غیرخالی',
                            default => $filter['operator'],
                        } }}
                    </span>
                    <code class="text-xs px-2 py-1 bg-white dark:bg-zinc-900 rounded">{{ $filter['value'] }}</code>
                    <flux:spacer />
                    <flux:button size="sm" variant="ghost" icon="x-mark" wire:click="removeFilter({{ $i }})" class="text-red-600" />
                </div>
            @endforeach

            <div class="grid grid-cols-1 md:grid-cols-4 gap-2">
                <flux:select wire:model="newFilterKey" placeholder="کلید...">
                    <flux:select.option value="">— انتخاب کلید —</flux:select.option>
                    @foreach ($this->availableKeys as $key)
                        <flux:select.option value="{{ $key }}">{{ $key }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:select wire:model="newFilterOperator">
                    <flux:select.option value="contains">شامل</flux:select.option>
                    <flux:select.option value="equals">برابر با</flux:select.option>
                    <flux:select.option value="gt">بزرگتر از</flux:select.option>
                    <flux:select.option value="gte">بزرگتر یا مساوی</flux:select.option>
                    <flux:select.option value="lt">کوچکتر از</flux:select.option>
                    <flux:select.option value="lte">کوچکتر یا مساوی</flux:select.option>
                    <flux:select.option value="empty">خالی</flux:select.option>
                    <flux:select.option value="not_empty">غیرخالی</flux:select.option>
                </flux:select>

                <flux:input wire:model="newFilterValue" placeholder="مقدار..." />

                <flux:button variant="primary" icon="plus" wire:click="addFilter">افزودن فیلتر</flux:button>
            </div>

            @if (!empty($filters))
                <div class="pt-2 border-t border-zinc-200 dark:border-zinc-700">
                    <flux:button size="sm" variant="ghost" wire:click="clearFilters" class="text-red-600">
                        پاک کردن همه فیلترها
                    </flux:button>
                </div>
            @endif
        </flux:card>
    @endif

    {{-- ============ BULK BAR (records) ============ --}}
    @if (!empty($selectedRecords))
        <flux:card class="p-3 bg-zinc-50 dark:bg-zinc-900/20 border-zinc-200 dark:border-zinc-800">
            <div class="flex flex-wrap items-center gap-2">
                <span class="text-sm font-medium text-zinc-900 dark:text-zinc-100">
                    {{ count($selectedRecords) }} رکورد انتخاب شده
                </span>

                <flux:spacer />

                @if ($showTrash)
                    <flux:button size="sm" variant="outline" icon="arrow-path" wire:click="bulkRestore">
                        بازیابی
                    </flux:button>
                    <flux:button
                        size="sm"
                        variant="danger"
                        icon="trash"
                        wire:click="bulkForceDelete"
                        wire:confirm="آیا مطمئنی؟ این عمل قابل بازگشت نیست."
                    >
                        حذف دائمی
                    </flux:button>
                @else
                    <flux:button size="sm" variant="outline" icon="pencil-square" wire:click="openBulkEdit">
                        ویرایش گروهی
                    </flux:button>




                     {{-- ✅ منوی کشویی خروجی --}}
                <flux:dropdown>
                    <flux:button size="sm" variant="outline" icon="arrow-down-tray">
                        خروجی ({{ count($selectedRecords) }})
                    </flux:button>

                    <flux:menu>
                        <flux:menu.item wire:click="exportSelected('json')" icon="document-text">
                            JSON
                        </flux:menu.item>
                        <flux:menu.item wire:click="exportSelected('ndjson')" icon="document-text">
                            NDJSON
                        </flux:menu.item>
                        <flux:menu.item wire:click="exportSelected('sqlite')" icon="circle-stack">
                            SQLite
                        </flux:menu.item>
                        <flux:menu.separator />
                        <flux:menu.item wire:click="exportSelected('csv')" icon="table-cells">
                            CSV (صفحه‌گسترده)
                        </flux:menu.item>
                    </flux:menu>
                </flux:dropdown>

                    <flux:button
                        size="sm"
                        variant="danger"
                        icon="trash"
                        wire:click="openDeleteModal"
                    >
                        انتقال به سطل آشغال
                    </flux:button>
                @endif

                <flux:button size="sm" variant="ghost" icon="x-mark" wire:click="clearSelection">
                    لغو انتخاب
                </flux:button>
            </div>
        </flux:card>
    @endif

    {{-- ============ COLUMN SELECTION BAR ============ --}}
    @if (!empty($selectedExportColumns))
        <flux:card class="p-3 bg-zinc-50 dark:bg-zinc-900 border-zinc-200 dark:border-zinc-700">
            <div class="flex flex-wrap items-center gap-2">
                <span class="text-sm font-medium text-zinc-800 dark:text-zinc-100">
                    {{ count($selectedExportColumns) }} ستون برای خروجی:
                </span>

                @foreach ($selectedExportColumns as $col)
                    @php $exportColumn = $this->availableColumns[$col] ?? null; @endphp
                    <code dir="ltr" class="text-xs px-2 py-1 bg-white dark:bg-zinc-950 rounded border border-zinc-200 dark:border-zinc-700">
                        {{ $exportColumn ? $exportColumn['key'].' · '.$exportColumn['short'] : $col }}
                    </code>
                @endforeach

                <flux:spacer />

                <flux:modal.trigger name="field-export-modal">
                    <flux:button size="sm" variant="primary" icon="arrow-down-tray">
                        خروجی این ستون‌ها
                    </flux:button>
                </flux:modal.trigger>

                <flux:button
                    size="sm"
                    variant="ghost"
                    icon="x-mark"
                    wire:click="clearExportColumns"
                >
                    لغو
                </flux:button>
            </div>
        </flux:card>
    @endif

    {{-- ============ CONTENT ============ --}}
    @if ($this->records->isEmpty())
        <flux:card class="text-center py-12">
            <div class="flex flex-col items-center gap-2">
                <flux:icon name="inbox" class="size-8 text-zinc-400" />
                <flux:text>
                    @if ($showTrash) سطل آشغال خالی است. @else رکوردی یافت نشد. @endif
                </flux:text>
                @if ($search !== '' || ! empty($filters))
                    <flux:text class="text-xs text-zinc-500">عبارت جستجو یا فیلترها را تغییر بده.</flux:text>
                @endif
            </div>
            @unless ($showTrash)
                <div class="mt-4">
                    <flux:button
                        :href="route('projects.records.create', ['current_team' => $team, 'project' => $project])"
                        variant="filled"
                        wire:navigate
                    >
                        اولین رکورد را بساز
                    </flux:button>
                </div>
            @endunless
        </flux:card>
    @else
        @if ($viewMode === 'table')
            @include('pages.projects.records.partials.table')
        @else
            @include('pages.projects.records.partials.tree')
        @endif

        @if ($paginationMode === 'infinite')
            <div class="mt-4 flex flex-col items-center gap-2">
                <flux:text class="text-xs text-neutral-500">
                    نمایش {{ $this->records->count() }} از {{ $this->records->total() }} رکورد
                </flux:text>

                @if ($this->hasMoreRecords)
                    <div
                        x-data="{
                            observing: false,
                            init() {
                                const target = this.$el;
                                const observer = new IntersectionObserver((entries) => {
                                    if (entries[0]?.isIntersecting && !this.observing) {
                                        this.observing = true;
                                        $wire.loadMore().finally(() => { this.observing = false; });
                                    }
                                }, { rootMargin: '240px' });
                                observer.observe(target);
                                this.$cleanup = () => observer.disconnect();
                            }
                        }"
                        wire:key="infinite-sentinel-{{ $this->records->count() }}"
                        class="flex justify-center py-2"
                    >
                        <flux:button type="button" variant="outline" icon="arrow-down" wire:click="loadMore">
                            بارگذاری ادامه ({{ $this->records->total() - $this->records->count() }} رکورد دیگر)
                        </flux:button>
                    </div>
                @else
                    <flux:text class="text-xs text-neutral-400">همه‌ی رکوردها نمایش داده شد.</flux:text>
                @endif
            </div>
        @else
            @include('pages.projects.records.partials.pagination', ['paginator' => $this->records])
        @endif
    @endif

    {{-- ============ MODALS ============ --}}
    @include('pages.projects.records.partials.column-picker')
    @include('pages.projects.records.partials.bulk-edit-modal')
    @include('pages.projects.records.partials.export-modal')
    @include('pages.projects.records.partials.field-export-modal')

    <flux:modal name="confirm-delete-modal" wire:model="showDeleteModal" class="max-w-sm">
        <div class="space-y-4">
            <flux:heading size="lg">تأیید حذف</flux:heading>
            <flux:text>
                @if ($pendingDeleteId)
                    این رکورد به سطل آشغال منتقل شود؟
                @else
                    {{ count($selectedRecords) }} رکورد انتخاب‌شده به سطل آشغال منتقل شوند؟
                @endif
            </flux:text>
            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="filled">انصراف</flux:button>
                </flux:modal.close>
                <flux:button variant="danger" wire:click="confirmDelete">بله، حذف</flux:button>
            </div>
        </div>
    </flux:modal>
</div>