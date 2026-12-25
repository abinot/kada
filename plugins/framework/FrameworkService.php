<?php

namespace Plugins\Framework;

use App\Core\Plugins\PluginManager;
use App\Core\Plugins\PluginRecordData;
use App\Enums\PluginScope;
use App\Models\Project;
use App\Models\Record;
use App\Models\RecordValue;
use Carbon\Carbon;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * چهارچوب‌ها بدون جدول اختصاصی و روی همان record_values مشترک ذخیره می‌شوند.
 *
 * تعریف هر چهارچوب روی یک رکورد پشتیبان با plugin_slug = framework نگهداری
 * می‌شود و رکوردهای واقعی فقط به UUID آن رکورد ارجاع می‌دهند.
 */
class FrameworkService
{
    public const PLUGIN = 'framework';

    public const KEY_KIND = '__kind';

    public const KEY_DEFINITION = '__definition';

    public const KEY_SCOPE_TYPE = '__scope_type';

    public const KEY_SCOPE_ID = '__scope_id';

    public const KEY_APPLIED_TEMPLATE = '__applied_template';

    public const KEY_APPLIED_AT = '__applied_at';

    public const KEY_STATUS = '__status';

    public const KIND_TEMPLATE = 'template';

    public const MODES = ['strict', 'loose'];

    public const FIELD_TYPES = [
        'string',
        'text',
        'integer',
        'decimal',
        'boolean',
        'date',
        'datetime',
        'json',
    ];

    public function __construct(
        private readonly PluginRecordData $data,
        private readonly PluginManager $manager,
        private readonly FrameworkReminders $reminders,
    ) {}

    /**
     * @param  array<string, mixed>  $definition
     * @return array<string, mixed>
     */
    public function createTemplate(
        array $definition,
        PluginScope $scope = PluginScope::Global,
        int|string|null $scopeId = null,
    ): array {
        $scopeId = $this->normalizeScopeId($scope, $scopeId);
        $this->authorize('frameworks.write', $scope, $scopeId);

        $normalized = $this->normalizeDefinition($definition);

        return DB::transaction(function () use ($normalized, $scope, $scopeId): array {
            $record = Record::create([
                'title' => $normalized['name'],
                'note' => $normalized['description'],
            ]);

            $this->data->set($record, self::PLUGIN, self::KEY_KIND, self::KIND_TEMPLATE, 'string');
            $this->data->set($record, self::PLUGIN, self::KEY_DEFINITION, $normalized, 'json');
            $this->data->set($record, self::PLUGIN, self::KEY_SCOPE_TYPE, $scope->value, 'string');
            $this->data->set($record, self::PLUGIN, self::KEY_SCOPE_ID, $scopeId, 'string');

            return $this->present($record, $normalized);
        });
    }

    /**
     * @param  Record|int|string|array<string, mixed>  $template
     * @return array<string, mixed>
     */
    public function getTemplate(
        Record|int|string|array $template,
        PluginScope $scope = PluginScope::Global,
        int|string|null $scopeId = null,
    ): array {
        $scopeId = $this->normalizeScopeId($scope, $scopeId);
        $this->authorize('frameworks.read', $scope, $scopeId);

        $record = $this->resolveTemplate($template);
        $this->assertUsableInScope($record, $scope, $scopeId);

        return $this->present($record, $this->definition($record));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listTemplates(
        PluginScope $scope = PluginScope::Global,
        int|string|null $scopeId = null,
    ): array {
        $scopeId = $this->normalizeScopeId($scope, $scopeId);
        $this->authorize('frameworks.read', $scope, $scopeId);

        $recordIds = RecordValue::query()
            ->where('plugin_slug', self::PLUGIN)
            ->where('key', self::KEY_KIND)
            ->where('value_string', self::KIND_TEMPLATE)
            ->pluck('record_id')
            ->all();

        $templates = [];

        $records = Record::query()->whereIn('id', $recordIds)->orderBy('id')->get();

        foreach ($records as $record) {
            if (! $this->isUsableInScope($record, $scope, $scopeId)) {
                continue;
            }

            try {
                $templates[] = $this->present($record, $this->definition($record));
            } catch (InvalidArgumentException) {
                continue;
            }
        }

        return $templates;
    }

    /**
     * @param  Record|int|string|array<string, mixed>  $template
     * @param  array<string, mixed>  $definition
     * @return array<string, mixed>
     */
    public function updateTemplate(
        Record|int|string|array $template,
        array $definition,
        PluginScope $scope = PluginScope::Global,
        int|string|null $scopeId = null,
    ): array {
        $scopeId = $this->normalizeScopeId($scope, $scopeId);
        $this->authorize('frameworks.write', $scope, $scopeId);

        $record = $this->resolveTemplate($template);

        if (! $this->isManagedInScope($record, $scope, $scopeId)) {
            throw new RuntimeException('Template is not manageable in the requested scope.');
        }

        $normalized = $this->normalizeDefinition($definition);

        if (RecordValue::query()->forPlugin(self::PLUGIN)->where('key', self::KEY_STATUS)
            ->whereNotIn('value_string', $normalized['workflow']['statuses'])
            ->whereIn('record_id', $this->appliedRecordIds($record))->exists()) {
            throw new InvalidArgumentException('وضعیتی که هنوز در رکوردها استفاده می‌شود قابل حذف نیست.');
        }

        return DB::transaction(function () use ($record, $normalized): array {
            $record->update([
                'title' => $normalized['name'],
                'note' => $normalized['description'],
            ]);
            $this->data->set($record, self::PLUGIN, self::KEY_DEFINITION, $normalized, 'json');

            return $this->present($record->fresh(), $normalized);
        });
    }

    /** @param  Record|int|string|array<string, mixed>  $template */
    public function deleteTemplate(
        Record|int|string|array $template,
        PluginScope $scope = PluginScope::Global,
        int|string|null $scopeId = null,
    ): bool {
        $scopeId = $this->normalizeScopeId($scope, $scopeId);
        $this->authorize('frameworks.write', $scope, $scopeId);

        $record = $this->resolveTemplate($template);

        if (! $this->isManagedInScope($record, $scope, $scopeId)) {
            throw new RuntimeException('Template is not manageable in the requested scope.');
        }

        DB::transaction(function () use ($record): void {
            $this->data->clear($record, self::PLUGIN);
            $record->forceDelete();
        });

        return true;
    }

    /**
     * @param  Record|int|string|array<string, mixed>  $template
     * @param  array<string, mixed>  $data
     * @return array<string, array{value: mixed, type: string}>
     */
    public function validateData(
        Record|int|string|array $template,
        array $data,
        PluginScope $scope = PluginScope::Global,
        int|string|null $scopeId = null,
        ?string $status = null,
    ): array {
        $scopeId = $this->normalizeScopeId($scope, $scopeId);
        $this->authorize('frameworks.apply', $scope, $scopeId);

        $record = $this->resolveTemplate($template);
        $this->assertUsableInScope($record, $scope, $scopeId);

        $definition = $this->definition($record);

        return $this->validateValues($definition, $data, FrameworkWorkflow::resolve($definition['workflow'], null, $status));
    }

    /**
     * @param  Record|int|string|array<string, mixed>  $template
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $attributes
     */
    public function createRecord(
        Record|int|string|array $template,
        array $data,
        array $attributes = [],
        ?Project $project = null,
        PluginScope $scope = PluginScope::Global,
        int|string|null $scopeId = null,
        ?string $status = null,
        bool $manualReminder = false,
    ): Record {
        if ($project) {
            Gate::authorize('view', $project);
            Gate::authorize('createRecord', $project);
            $this->assertProjectScope($project, $scope, $scopeId);
        }

        $scopeId = $this->normalizeScopeId($scope, $scopeId);
        $this->authorize('frameworks.apply', $scope, $scopeId);

        $anchor = $this->resolveTemplate($template);
        $this->assertUsableInScope($anchor, $scope, $scopeId);

        $definition = $this->definition($anchor);
        $status = FrameworkWorkflow::resolve($definition['workflow'], null, $status ?? $attributes['status'] ?? null);
        $normalized = $this->validateValues($definition, $data, $status);

        $title = $attributes['title'] ?? $definition['name'];
        $note = $attributes['note'] ?? null;

        if (! is_string($title) || mb_strlen($title) > 255) {
            throw ValidationException::withMessages([
                'title' => ['عنوان باید متن و حداکثر ۲۵۵ کاراکتر باشد.'],
            ]);
        }

        if ($note !== null && ! is_string($note)) {
            throw ValidationException::withMessages([
                'note' => ['یادداشت باید متن باشد.'],
            ]);
        }

        return DB::transaction(function () use ($anchor, $definition, $normalized, $title, $note, $project, $status, $manualReminder): Record {
            $record = Record::create([
                'title' => $title === '' ? null : $title,
                'note' => $note === '' ? null : $note,
            ]);

            if ($project) {
                $record->projects()->attach($project->id, ['added_by' => auth()->id()]);
            }

            $this->writeValues($record, $anchor, $normalized, $status);
            $this->reminders->sync($record, $project, $definition, $status, $manualReminder);
            $record->completeInitialHistory();

            return $record->refresh();
        });
    }

    /**
     * @param  Record|int|string|array<string, mixed>  $template
     * @param  array<string, mixed>  $data
     */
    public function applyToRecord(
        Record $record,
        Record|int|string|array $template,
        array $data,
        PluginScope $scope = PluginScope::Global,
        int|string|null $scopeId = null,
        bool $logHistory = true,
        ?string $status = null,
        ?Project $project = null,
        bool $manualReminder = false,
    ): Record {
        $scopeId = $this->normalizeScopeId($scope, $scopeId);
        $this->authorize('frameworks.apply', $scope, $scopeId);

        if ($record->trashed()) {
            throw new InvalidArgumentException('امکان اعمال چهارچوب روی رکورد حذف‌شده وجود ندارد.');
        }

        $anchor = $this->resolveTemplate($template);
        $this->assertUsableInScope($anchor, $scope, $scopeId);

        if ($record->is($anchor)) {
            throw new InvalidArgumentException('نمی‌توان چهارچوب را روی خودش اعمال کرد.');
        }

        return DB::transaction(function () use ($record, $anchor, $data, $status, $project, $scope, $scopeId, $logHistory, $manualReminder): Record {
            $record = Record::query()->lockForUpdate()->findOrFail($record->id);
            $project ??= Project::query()->whereHas('records', fn (Builder $query) => $query->whereKey($record->id))->orderBy('id')->first();
            if ($project) {
                $this->assertProjectScope($project, $scope, $scopeId);
                Gate::authorize('view', $project);
                abort_unless($project->activeRecords()->whereKey($record->id)->exists(), 404);
                Gate::authorize('updateRecord', [$project, $record]);
            }

            $appliedUuid = $this->data->get($record, self::PLUGIN, self::KEY_APPLIED_TEMPLATE);
            if ($appliedUuid && $appliedUuid !== $anchor->uuid && $this->hasAppliedTemplate($record)) {
                throw ValidationException::withMessages(['__template' => 'چهارچوب این رکورد قابل تغییر نیست.']);
            }

            $definition = $this->definition($anchor);
            $current = $appliedUuid === $anchor->uuid ? $this->status($record) : null;
            $status = FrameworkWorkflow::resolve($definition['workflow'], $current, $status);
            $before = $logHistory ? $record->historySnapshot() : null;
            $normalized = $this->validateValues($definition, $data, $status, self::values($record));
            $this->writeValues($record, $anchor, $normalized, $status, $current);
            $record->recalculateFormulas();
            $this->reminders->sync($record, $project, $definition, $status, $manualReminder);
            $fresh = $record->fresh();

            if ($before !== null) {
                $fresh->logChanges($before, 'framework_applied', additionalChanges: FrameworkWorkflow::statusChange($current, $status));
            }

            return $fresh;
        });
    }

    public function hasAppliedTemplate(Record $record): bool
    {
        $uuid = $this->data->get($record, self::PLUGIN, self::KEY_APPLIED_TEMPLATE);

        return is_string($uuid) && Record::query()->where('uuid', $uuid)->exists();
    }

    public function status(Record $record): ?string
    {
        return $this->data->get($record, self::PLUGIN, self::KEY_STATUS);
    }

    /** @return array<string, mixed> */
    public static function values(Record $record): array
    {
        return RecordValue::query()->whereBelongsTo($record)->core()->whereNull('parent_id')
            ->orderBy('sort_order')->orderBy('id')->get()->unique('key')
            ->mapWithKeys(fn (RecordValue $row): array => [$row->key => $row->typedValue()])->all();
    }

    private function assertProjectScope(Project $project, PluginScope $scope, int|string|null $scopeId): void
    {
        abort_if(($scope === PluginScope::Team && $project->team_id !== (int) $scopeId)
            || ($scope === PluginScope::Project && $project->id !== (int) $scopeId), 403);
    }

    /**
     * چهارچوب متصل به یک رکورد را در محدوده‌ی داده‌شده برمی‌گرداند.
     *
     * @return array<string, mixed>|null
     */
    public function appliedTemplate(
        Record $record,
        PluginScope $scope = PluginScope::Team,
        int|string|null $scopeId = null,
    ): ?array {
        $scopeId = $this->normalizeScopeId($scope, $scopeId);
        $this->authorize('frameworks.read', $scope, $scopeId);

        if ($record->trashed()) {
            return null;
        }

        $uuid = $this->data->get($record, self::PLUGIN, self::KEY_APPLIED_TEMPLATE);

        if (! is_string($uuid) || $uuid === '') {
            return null;
        }

        try {
            $anchor = $this->resolveTemplate($uuid);
        } catch (InvalidArgumentException) {
            return null;
        }

        if ($anchor->trashed() || ! $this->isUsableInScope($anchor, $scope, $scopeId)) {
            return null;
        }

        try {
            return $this->present($anchor, $this->definition($anchor));
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @param  Record|int|string|array<string, mixed>  $template
     * @return array<int, array{value: mixed, count: int}>
     */
    public function suggestedValues(
        Record|int|string|array $template,
        string $key,
        int $limit = 5,
        PluginScope $scope = PluginScope::Global,
        int|string|null $scopeId = null,
        ?Project $project = null,
    ): array {
        return $this->suggestionsForFields($template, [$key], $limit, $scope, $scopeId, $project)[$key] ?? [];
    }

    /**
     * @param  Record|int|string|array<string, mixed>  $template
     * @param  list<string>  $keys
     * @return array<string, list<array{value: mixed, count: int}>>
     */
    public function suggestionsForFields(
        Record|int|string|array $template,
        array $keys,
        int $limit = 5,
        PluginScope $scope = PluginScope::Global,
        int|string|null $scopeId = null,
        ?Project $project = null,
    ): array {
        $scopeId = $this->normalizeScopeId($scope, $scopeId);
        $this->authorizeAny(['frameworks.read', 'frameworks.apply'], $scope, $scopeId);

        if ($limit < 1 || $limit > 50) {
            throw new InvalidArgumentException('Limit must be between 1 and 50.');
        }

        $anchor = $this->resolveTemplate($template);
        $this->assertUsableInScope($anchor, $scope, $scopeId);

        $definition = $this->definition($anchor);
        $types = array_column($definition['fields'], 'type', 'key');

        foreach ($keys as $key) {
            if ($key === '' || mb_strlen($key) > 100 || str_contains($key, "\0") || str_starts_with($key, '__')) {
                throw new InvalidArgumentException('Invalid field key.');
            }
            if (! isset($types[$key]) && $definition['mode'] === 'strict') {
                throw new InvalidArgumentException("Field [{$key}] is not defined in this template.");
            }
        }

        if ($project) {
            Gate::authorize('view', $project);
            $this->assertProjectScope($project, $scope, $scopeId);
        }

        $rows = RecordValue::query()
            ->core()
            ->whereIn('record_id', $this->appliedRecordIds($anchor))
            ->when($project, fn ($query) => $query->whereIn('record_id', $project->activeRecords()->select('records.id')))
            ->whereNull('parent_id')
            ->whereIn('key', $keys)
            ->whereHas('record')
            ->cursor();

        $counts = [];

        foreach ($rows as $row) {
            $value = $row->typedValue();

            if ($value === null) {
                continue;
            }

            $display = $this->displayValue($value, $types[$row->key] ?? null);
            $signature = json_encode($display, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

            $counts[$row->key][$signature] ??= ['value' => $display, 'count' => 0];
            $counts[$row->key][$signature]['count']++;
        }

        $result = [];
        foreach ($counts as $key => $items) {
            usort($items, fn (array $a, array $b): int => ($b['count'] <=> $a['count']) ?: strcmp(
                json_encode($a['value'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                json_encode($b['value'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ));
            $result[$key] = array_slice($items, 0, $limit);
        }

        return $result;
    }

    /** @return Builder<RecordValue> */
    private function appliedRecordIds(Record $anchor): Builder
    {
        return RecordValue::query()->forPlugin(self::PLUGIN)
            ->where('key', self::KEY_APPLIED_TEMPLATE)
            ->where('value_string', $anchor->uuid)
            ->select('record_id');
    }

    /**
     * @param  array<string, mixed>  $definition
     * @param  array<array-key, mixed>  $input
     * @param  array<string, mixed>  $existing
     * @return array<string, array{value: mixed, type: string}>
     */
    private function validateValues(array $definition, array $input, ?string $status, array $existing = []): array
    {
        foreach (array_keys($input) as $rawKey) {
            if (! is_string($rawKey)) {
                throw new InvalidArgumentException('Field keys must be strings.');
            }
        }

        $fields = array_column($definition['fields'], null, 'key');
        $visible = FrameworkWorkflow::visibleFields($definition, $input + $existing, $status);

        $errors = [];
        $normalized = [];

        foreach (array_keys($input) as $key) {
            if (str_starts_with($key, '__')) {
                $errors[$key][] = "کلید «{$key}» مجاز نیست.";

                continue;
            }

            if (! isset($fields[$key]) && $definition['mode'] === 'strict') {
                $errors[$key][] = "فیلد «{$key}» در این چهارچوب تعریف نشده است.";
            }
        }

        foreach ($visible as $field) {
            $key = $field['key'];
            $label = $field['label'];
            $hasInput = array_key_exists($key, $input);
            $value = $hasInput ? $input[$key] : ($existing[$key] ?? null);

            if ($this->isEmpty($value)) {
                if ($field['required']) {
                    $errors[$key][] = "فیلد «{$label}» الزامی است.";

                    continue;
                }

                if ($hasInput) {
                    $normalized[$key] = ['value' => null, 'type' => $field['type']];
                }

                continue;
            }

            [$ok, $casted, $error] = $this->normalizeValue($field, $value);

            if (! $ok) {
                $errors[$key][] = $error;

                continue;
            }

            if ($hasInput) {
                $normalized[$key] = ['value' => $casted, 'type' => $field['type']];
            }
        }

        if ($definition['mode'] === 'loose') {
            foreach ($input as $key => $value) {
                if (isset($fields[$key]) || str_starts_with($key, '__')) {
                    continue;
                }

                if ($key === '' || mb_strlen($key) > 100 || str_contains($key, "\0")) {
                    $errors[$key][] = 'کلید فیلد باید بین ۱ تا ۱۰۰ کاراکتر باشد.';

                    continue;
                }

                $normalized[$key] = ['value' => $value, 'type' => 'auto'];
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $field
     * @return array{0: bool, 1: mixed, 2: ?string}
     */
    private function normalizeValue(array $field, mixed $value): array
    {
        $label = $field['label'];
        $type = $field['type'];

        $result = match ($type) {
            'string' => $this->normalizeString($value, true),
            'text' => $this->normalizeString($value, false),
            'integer' => $this->normalizeInteger($value),
            'decimal' => $this->normalizeDecimal($value),
            'boolean' => $this->normalizeBoolean($value),
            'date' => $this->normalizeDate($value),
            'datetime' => $this->normalizeDateTime($value),
            'json' => $this->normalizeJson($value),
            default => [false, null, "نوع فیلد «{$label}» پشتیبانی نمی‌شود."],
        };

        if (! $result[0]) {
            return $result;
        }

        $casted = $result[1];

        if ($field['allowed'] !== []) {
            $allowed = array_map(fn (mixed $item): string => $this->comparable($item), $field['allowed']);
            $current = $this->comparable($casted);

            if (! in_array($current, $allowed, true)) {
                return [false, null, "مقدار فیلد «{$label}» مجاز نیست."];
            }
        }

        if ($field['pattern'] !== null) {
            $string = $this->comparable($casted);
            $matched = @preg_match($this->compilePattern($field['pattern']), $string);

            if ($matched !== 1) {
                return [false, null, "مقدار فیلد «{$label}» با الگوی مجاز مطابقت ندارد."];
            }
        }

        if (in_array($type, ['integer', 'decimal', 'date', 'datetime'], true)) {
            $comparable = $casted instanceof DateTimeInterface ? $this->comparable($casted) : $casted;
            if ($field['min'] !== null && $comparable < $field['min']) {
                return [false, null, "مقدار فیلد «{$label}» نباید کمتر از {$field['min']} باشد."];
            }

            if ($field['max'] !== null && $comparable > $field['max']) {
                return [false, null, "مقدار فیلد «{$label}» نباید بیشتر از {$field['max']} باشد."];
            }
        }

        if (is_string($casted)) {
            $length = mb_strlen($casted);

            if ($field['min_length'] !== null && $length < $field['min_length']) {
                return [false, null, "طول فیلد «{$label}» نباید کمتر از {$field['min_length']} کاراکتر باشد."];
            }

            if ($field['max_length'] !== null && $length > $field['max_length']) {
                return [false, null, "طول فیلد «{$label}» نباید بیشتر از {$field['max_length']} کاراکتر باشد."];
            }
        }

        return [true, $casted, null];
    }

    /**
     * @return array{0: bool, 1: mixed, 2: ?string}
     */
    private function normalizeString(mixed $value, bool $short): array
    {
        if (! is_string($value)) {
            return [false, null, 'مقدار باید متن باشد.'];
        }

        if ($short && mb_strlen($value) > 255) {
            return [false, null, 'طول متن کوتاه نباید بیشتر از ۲۵۵ کاراکتر باشد.'];
        }

        return [true, $value, null];
    }

    /**
     * @return array{0: bool, 1: mixed, 2: ?string}
     */
    private function normalizeInteger(mixed $value): array
    {
        if (is_int($value)) {
            return [true, $value, null];
        }

        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            $filtered = filter_var($value, FILTER_VALIDATE_INT);

            if ($filtered !== false) {
                return [true, $filtered, null];
            }
        }

        return [false, null, 'مقدار باید عدد صحیح باشد.'];
    }

    /**
     * @return array{0: bool, 1: mixed, 2: ?string}
     */
    private function normalizeDecimal(mixed $value): array
    {
        if (is_int($value) || is_float($value)) {
            if (is_finite((float) $value)) {
                return [true, (float) $value, null];
            }

            return [false, null, 'مقدار باید عدد اعشاری معتبر باشد.'];
        }

        if (is_string($value) && preg_match('/^-?\d+(?:\.\d+)?$/', $value) === 1) {
            $float = (float) $value;

            if (is_finite($float)) {
                return [true, $float, null];
            }
        }

        return [false, null, 'مقدار باید عدد اعشاری باشد.'];
    }

    /**
     * @return array{0: bool, 1: mixed, 2: ?string}
     */
    private function normalizeBoolean(mixed $value): array
    {
        if (is_bool($value)) {
            return [true, $value, null];
        }

        if (is_int($value) && ($value === 0 || $value === 1)) {
            return [true, $value === 1, null];
        }

        if (is_string($value)) {
            $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

            if ($parsed !== null) {
                return [true, $parsed, null];
            }
        }

        return [false, null, 'مقدار باید بله یا خیر باشد.'];
    }

    /**
     * @return array{0: bool, 1: mixed, 2: ?string}
     */
    private function normalizeDate(mixed $value): array
    {
        if ($value instanceof DateTimeInterface) {
            return [true, $value->format('Y-m-d'), null];
        }

        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

            if ($date !== false && $date->format('Y-m-d') === $value) {
                return [true, $value, null];
            }
        }

        return [false, null, 'تاریخ باید به شکل YYYY-MM-DD و معتبر باشد.'];
    }

    /**
     * @return array{0: bool, 1: mixed, 2: ?string}
     */
    private function normalizeDateTime(mixed $value): array
    {
        if ($value instanceof DateTimeInterface) {
            return [true, Carbon::instance($value), null];
        }

        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?$/D', $value)) {
            return [false, null, 'تاریخ و زمان معتبر نیست.'];
        }

        $value = str_replace('T', ' ', $value);
        $format = strlen($value) === 16 ? 'Y-m-d H:i' : 'Y-m-d H:i:s';
        $date = DateTimeImmutable::createFromFormat('!'.$format, $value);
        if (! $date || $date->format($format) !== $value) {
            return [false, null, 'تاریخ و زمان معتبر نیست.'];
        }

        return [true, Carbon::instance($date), null];
    }

    /**
     * @return array{0: bool, 1: mixed, 2: ?string}
     */
    private function normalizeJson(mixed $value): array
    {
        if (is_array($value)) {
            try {
                json_encode($value, JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                return [false, null, 'مقدار JSON معتبر نیست.'];
            }

            return [true, $value, null];
        }

        if (is_string($value)) {
            try {
                json_decode($value, true, 512, JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                return [false, null, 'مقدار JSON معتبر نیست.'];
            }

            return [true, $value, null];
        }

        return [false, null, 'مقدار باید JSON معتبر باشد.'];
    }

    /**
     * @param  array<string, array{value: mixed, type: string}>  $normalized
     */
    private function writeValues(Record $record, Record $anchor, array $normalized, ?string $status, ?string $previous = null): void
    {
        foreach ($normalized as $key => $entry) {
            $record->setValue($key, $entry['value'], $entry['type']);
        }

        $this->data->set($record, self::PLUGIN, self::KEY_APPLIED_TEMPLATE, $anchor->uuid, 'string');
        $this->data->set($record, self::PLUGIN, self::KEY_APPLIED_AT, Carbon::now(), 'datetime');
        if ($status !== null && $status !== $previous) {
            $this->data->set($record, self::PLUGIN, self::KEY_STATUS, $status, 'string');
        } elseif ($status === null) {
            $this->data->remove($record, self::PLUGIN, self::KEY_STATUS);
        }
    }

    /**
     * @param  array<string, mixed>  $definition
     * @return array<string, mixed>
     */
    private function normalizeDefinition(array $definition): array
    {
        $name = isset($definition['name']) && is_string($definition['name']) ? trim($definition['name']) : '';

        if ($name === '') {
            throw new InvalidArgumentException('نام چهارچوب الزامی است.');
        }

        if (mb_strlen($name) > 255) {
            throw new InvalidArgumentException('نام چهارچوب نباید بیش از ۲۵۵ نویسه باشد.');
        }

        $description = null;

        if (isset($definition['description']) && $definition['description'] !== '') {
            if (! is_string($definition['description'])) {
                throw new InvalidArgumentException('توضیحات چهارچوب باید متن باشد.');
            }

            $description = trim($definition['description']);
        }

        $mode = $definition['mode'] ?? 'loose';

        if (! is_string($mode) || ! in_array($mode, self::MODES, true)) {
            throw new InvalidArgumentException('حالت چهارچوب باید strict یا loose باشد.');
        }

        $rawFields = $definition['fields'] ?? [];

        if (! is_array($rawFields)) {
            throw new InvalidArgumentException('فیلدهای چهارچوب باید آرایه باشد.');
        }

        $fields = [];
        $keys = [];

        foreach ($rawFields as $index => $rawField) {
            if (! is_array($rawField)) {
                throw new InvalidArgumentException('تعریف هر فیلد باید آرایه باشد.');
            }

            if (is_string($index) && ! array_key_exists('key', $rawField)) {
                $rawField['key'] = $index;
            }

            $field = $this->normalizeField($rawField);

            if (isset($keys[strtolower($field['key'])])) {
                throw new InvalidArgumentException("کلید فیلد «{$field['key']}» تکراری است.");
            }

            $keys[strtolower($field['key'])] = true;
            $fields[] = $field;
        }

        $workflow = FrameworkWorkflow::normalize($definition['workflow'] ?? []);
        $fields = FrameworkWorkflow::normalizeConditions($fields, $workflow['statuses']);
        $reminders = $definition['reminders'] ?? [$definition['reminder'] ?? []];
        if (! is_array($reminders) || ! array_is_list($reminders)) {
            throw new InvalidArgumentException('فهرست یادآورها معتبر نیست.');
        }

        $normalizedReminders = [];
        $scheduled = [];
        foreach ($reminders as $reminder) {
            $config = $this->normalizeReminderConfig($reminder, $fields, $workflow['statuses']);
            if ($config['enabled']) {
                if (isset($scheduled[$config['due_field']])) {
                    throw new InvalidArgumentException('برای هر فیلد سررسید فقط یک یادآور انتخاب کنید.');
                }
                $scheduled[$config['due_field']] = true;
            }
            $normalizedReminders[] = $config;
        }

        return [
            'name' => $name,
            'description' => $description,
            'mode' => $mode,
            'fields' => $fields,
            'workflow' => $workflow,
            'reminder' => $normalizedReminders[0] ?? $this->normalizeReminderConfig([], $fields, []),
            'reminders' => $normalizedReminders,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $fields
     * @param  list<string>  $statuses
     * @return array{enabled: bool, due_field: string|null, days_before: int, interval_days: int, message: string|null, show_me: bool, statuses?: list<string>}
     */
    private function normalizeReminderConfig(mixed $raw, array $fields, array $statuses): array
    {
        if (! is_array($raw) || ! is_array($raw['statuses'] ?? [])) {
            throw new InvalidArgumentException('تنظیمات یادآور معتبر نیست.');
        }

        $enabled = filter_var($raw['enabled'] ?? isset($raw['due_field']), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        $dueField = isset($raw['due_field']) && is_string($raw['due_field']) ? trim($raw['due_field']) : null;
        $dueField = $dueField === '' ? null : $dueField;

        $daysBefore = filter_var($raw['days_before'] ?? 7, FILTER_VALIDATE_INT);
        $interval = filter_var($raw['interval_days'] ?? 1, FILTER_VALIDATE_INT);
        if ($enabled === null || $daysBefore === false || $daysBefore < 0 || $daysBefore > 365 || $interval === false || $interval < 1 || $interval > 365) {
            throw new InvalidArgumentException('شروع یادآوری باید بین ۰ و ۳۶۵ روز و فاصلهٔ تکرار بین ۱ و ۳۶۵ روز باشد.');
        }

        $message = isset($raw['message']) && is_string($raw['message']) && trim($raw['message']) !== ''
            ? mb_substr(trim($raw['message']), 0, 1000)
            : null;

        $showMe = array_key_exists('show_me', $raw) ? (bool) $raw['show_me'] : true;

        if ($enabled) {
            foreach ($raw['statuses'] ?? [] as $status) {
                if (! in_array($status, $statuses, true)) {
                    throw new InvalidArgumentException('وضعیت انتخاب‌شده برای یادآور معتبر نیست.');
                }
            }

            if ($dueField === null) {
                throw new InvalidArgumentException('برای یادآور خودکار چهارچوب، فیلد سررسید را انتخاب کنید.');
            }

            $due = array_column($fields, null, 'key')[$dueField] ?? null;

            if (! $due) {
                throw new InvalidArgumentException("فیلد سررسید «{$dueField}» در این چهارچوب تعریف نشده است.");
            }

            if (! in_array($due['type'], ['date', 'datetime'], true)) {
                throw new InvalidArgumentException('فیلد سررسید یادآور باید از نوع تاریخ یا تاریخ و زمان باشد.');
            }
        }

        return [
            'enabled' => $enabled,
            'due_field' => $dueField,
            'days_before' => $daysBefore,
            'interval_days' => $interval,
            'message' => $message,
            'show_me' => $showMe,
            ...($enabled && ! empty($raw['statuses']) ? ['statuses' => array_values(array_unique($raw['statuses']))] : []),
        ];
    }

    /**
     * @param  array<string, mixed>  $field
     * @return array<string, mixed>
     */
    private function normalizeField(array $field): array
    {
        $key = isset($field['key']) && is_string($field['key']) ? trim($field['key']) : '';

        if (
            $key === ''
            || mb_strlen($key) > 100
            || str_starts_with($key, '__')
            || preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/', $key) !== 1
        ) {
            throw new InvalidArgumentException("کلید فیلد «{$key}» معتبر نیست.");
        }

        $label = isset($field['label']) && is_string($field['label']) && trim($field['label']) !== ''
            ? trim($field['label'])
            : $key;

        $type = $field['type'] ?? 'string';

        if (! is_string($type) || ! in_array($type, self::FIELD_TYPES, true)) {
            throw new InvalidArgumentException("نوع فیلد «{$key}» پشتیبانی نمی‌شود.");
        }

        $required = false;

        if (array_key_exists('required', $field)) {
            if (is_bool($field['required'])) {
                $required = $field['required'];
            } else {
                $parsed = filter_var($field['required'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

                if ($parsed === null) {
                    throw new InvalidArgumentException("مقدار required فیلد «{$key}» باید بله یا خیر باشد.");
                }

                $required = $parsed;
            }
        }

        $pattern = $field['pattern'] ?? $field['regex'] ?? null;

        if ($pattern !== null && $pattern !== '') {
            if (! is_string($pattern) || mb_strlen($pattern) > 500) {
                throw new InvalidArgumentException("الگوی فیلد «{$key}» باید متن و حداکثر ۵۰۰ نویسه باشد.");
            }

            $regex = $this->compilePattern($pattern);

            if (@preg_match($regex, '') === false) {
                throw new InvalidArgumentException("الگوی فیلد «{$key}» معتبر نیست.");
            }
        } else {
            $pattern = null;
        }

        $allowed = $field['allowed'] ?? [];

        if (! is_array($allowed)) {
            throw new InvalidArgumentException("لیست مقادیر مجاز فیلد «{$key}» باید آرایه باشد.");
        }

        $normalizedAllowed = [];

        foreach ($allowed as $item) {
            if (! is_scalar($item)) {
                throw new InvalidArgumentException("مقادیر مجاز فیلد «{$key}» باید ساده باشند.");
            }

            $normalizedAllowed[] = $item;
        }

        $min = $this->normalizeBound($field['min'] ?? null, $type, $key, 'حداقل');
        $max = $this->normalizeBound($field['max'] ?? null, $type, $key, 'حداکثر');

        if ($min !== null && $max !== null && $min > $max) {
            throw new InvalidArgumentException("حداقل فیلد «{$key}» نمی‌تواند از حداکثر بیشتر باشد.");
        }

        $text = in_array($type, ['string', 'text'], true);
        $minLength = $this->normalizeLength($field['min_length'] ?? ($text ? $min : null), $key, 'حداقل طول');
        $maxLength = $this->normalizeLength($field['max_length'] ?? ($text ? $max : null), $key, 'حداکثر طول');

        if ($minLength !== null && $maxLength !== null && $minLength > $maxLength) {
            throw new InvalidArgumentException("حداقل طول فیلد «{$key}» نمی‌تواند از حداکثر بیشتر باشد.");
        }

        if ($type === 'string' && max($minLength, $maxLength) > 255) {
            throw new InvalidArgumentException("طول فیلد متنی «{$key}» نباید بیشتر از ۲۵۵ باشد.");
        }

        return [
            'key' => $key,
            'label' => $label,
            'type' => $type,
            'required' => $required,
            'pattern' => $pattern,
            'allowed' => $normalizedAllowed,
            'min' => $min,
            'max' => $max,
            'min_length' => $minLength,
            'max_length' => $maxLength,
            'visible_if' => $field['visible_if'] ?? null,
            'required_if' => $field['required_if'] ?? null,
        ];
    }

    private function normalizeBound(mixed $value, string $type, string $key, string $name): int|float|string|null
    {
        if ($value === null) {
            return null;
        }

        if (in_array($type, ['string', 'text'], true)) {
            return $this->normalizeLength($value, $key, $name);
        }

        if (in_array($type, ['date', 'datetime'], true)) {
            [$valid, $date] = $type === 'date' ? $this->normalizeDate($value) : $this->normalizeDateTime($value);
            if (! $valid) {
                throw new InvalidArgumentException("تاریخ {$name} فیلد «{$key}» معتبر نیست.");
            }

            return $this->comparable($date);
        }

        if (! is_int($value) && ! is_float($value) && ! (is_string($value) && is_numeric($value))) {
            throw new InvalidArgumentException("مقدار {$name} فیلد «{$key}» باید عدد باشد.");
        }

        $number = (float) $value;

        if (! is_finite($number)) {
            throw new InvalidArgumentException("مقدار {$name} فیلد «{$key}» معتبر نیست.");
        }

        return is_int($value) ? $value : $number;
    }

    private function normalizeLength(mixed $value, string $key, string $name): ?int
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value) && $value >= 0) {
            return $value;
        }

        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        throw new InvalidArgumentException("مقدار {$name} فیلد «{$key}» باید عدد صحیح نامنفی باشد.");
    }

    private function compilePattern(string $pattern): string
    {
        foreach (['~', '#', '%', '!', '@', ';'] as $delimiter) {
            if (! str_contains($pattern, $delimiter)) {
                return $delimiter.'(*LIMIT_MATCH=100000)(*LIMIT_DEPTH=1000)'.$pattern.$delimiter.'u';
            }
        }

        throw new InvalidArgumentException('الگوی فیلد معتبر نیست.');
    }

    private function comparable(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        if (is_array($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }

        return (string) $value;
    }

    private function displayValue(mixed $value, ?string $type): mixed
    {
        if ($value instanceof DateTimeInterface) {
            return $type === 'date' ? $value->format('Y-m-d') : $value->format('Y-m-d H:i:s');
        }

        return $value;
    }

    private function isEmpty(mixed $value): bool
    {
        return $value === null || (is_string($value) && trim($value) === '') || $value === [];
    }

    /** @param  Record|int|string|array<string, mixed>  $template */
    private function resolveTemplate(Record|int|string|array $template): Record
    {
        if (is_array($template)) {
            $template = $template['uuid'] ?? $template['id'] ?? throw new InvalidArgumentException('چهارچوب پیدا نشد.');
        }

        if ($template instanceof Record) {
            $record = $template;
        } else {
            $query = Record::query();

            if (is_int($template) || (is_string($template) && ctype_digit($template))) {
                $query->whereKey((int) $template);
            } else {
                $query->where('uuid', (string) $template);
            }

            $record = $query->first();
        }

        if (! $record) {
            throw new InvalidArgumentException('چهارچوب پیدا نشد.');
        }

        $kind = $this->data->get($record, self::PLUGIN, self::KEY_KIND);

        if ($kind !== self::KIND_TEMPLATE) {
            throw new InvalidArgumentException('رکورد انتخاب‌شده چهارچوب نیست.');
        }

        return $record;
    }

    /**
     * @return array<string, mixed>
     */
    private function definition(Record $template): array
    {
        $raw = $this->data->get($template, self::PLUGIN, self::KEY_DEFINITION);

        if (is_string($raw)) {
            try {
                $raw = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                throw new InvalidArgumentException('تعریف چهارچوب ذخیره‌شده معتبر نیست.');
            }
        }

        if (! is_array($raw)) {
            throw new InvalidArgumentException('تعریف چهارچوب ذخیره‌شده معتبر نیست.');
        }

        return $this->normalizeDefinition($raw);
    }

    /**
     * @param  array<string, mixed>  $definition
     * @return array<string, mixed>
     */
    private function present(Record $record, array $definition): array
    {
        $scopeType = $this->data->get($record, self::PLUGIN, self::KEY_SCOPE_TYPE);
        $scopeId = $this->data->get($record, self::PLUGIN, self::KEY_SCOPE_ID);

        return array_merge($definition, [
            'id' => $record->id,
            'uuid' => $record->uuid,
            'scope_type' => $scopeType,
            'scope_id' => $scopeId,
        ]);
    }

    private function isUsableInScope(Record $record, PluginScope $scope, int|string|null $scopeId): bool
    {
        $type = $this->data->get($record, self::PLUGIN, self::KEY_SCOPE_TYPE);

        if ($type === PluginScope::Global->value) {
            return true;
        }

        return $type === $scope->value
            && (string) $this->data->get($record, self::PLUGIN, self::KEY_SCOPE_ID) === (string) $scopeId;
    }

    private function isManagedInScope(Record $record, PluginScope $scope, int|string|null $scopeId): bool
    {
        $type = $this->data->get($record, self::PLUGIN, self::KEY_SCOPE_TYPE);

        return $type === $scope->value
            && (string) $this->data->get($record, self::PLUGIN, self::KEY_SCOPE_ID) === (string) $scopeId;
    }

    private function assertUsableInScope(Record $record, PluginScope $scope, int|string|null $scopeId): void
    {
        if (! $this->isUsableInScope($record, $scope, $scopeId)) {
            throw new RuntimeException('Template is not available in the requested scope.');
        }
    }

    private function normalizeScopeId(PluginScope $scope, int|string|null $scopeId): ?string
    {
        if ($scope === PluginScope::Global) {
            return null;
        }

        if ($scopeId === null || $scopeId === '') {
            throw new InvalidArgumentException("Scope [{$scope->value}] requires an id.");
        }

        if (! is_int($scopeId) && ! ctype_digit($scopeId)) {
            throw new InvalidArgumentException("Scope id [{$scopeId}] must be an integer.");
        }

        return (string) (int) $scopeId;
    }

    private function authorize(string $permission, PluginScope $scope, int|string|null $scopeId): void
    {
        if (! $this->manager->allows(self::PLUGIN, $permission, $scope, $scopeId)) {
            throw new RuntimeException(
                "Framework plugin is not allowed to [{$permission}] in scope [{$scope->scopeKey($scopeId)}]."
            );
        }
    }

    /**
     * @param  array<int, string>  $permissions
     */
    private function authorizeAny(array $permissions, PluginScope $scope, int|string|null $scopeId): void
    {
        foreach ($permissions as $permission) {
            if ($this->manager->allows(self::PLUGIN, $permission, $scope, $scopeId)) {
                return;
            }
        }

        throw new RuntimeException(
            "Framework plugin is not allowed in scope [{$scope->scopeKey($scopeId)}]."
        );
    }
}
