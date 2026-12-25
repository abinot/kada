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
use Illuminate\Support\Facades\DB;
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

        $record = Record::create([
            'title' => $normalized['name'],
            'note' => $normalized['description'],
        ]);

        $this->data->set($record, self::PLUGIN, self::KEY_KIND, self::KIND_TEMPLATE, 'string');
        $this->data->set($record, self::PLUGIN, self::KEY_DEFINITION, $normalized, 'json');
        $this->data->set($record, self::PLUGIN, self::KEY_SCOPE_TYPE, $scope->value, 'string');
        $this->data->set(
            $record,
            self::PLUGIN,
            self::KEY_SCOPE_ID,
            $scopeId === null ? null : (string) $scopeId,
            'string',
        );

        return $this->present($record, $normalized);
    }

    /**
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

        $record->update([
            'title' => $normalized['name'],
            'note' => $normalized['description'],
        ]);
        $this->data->set($record, self::PLUGIN, self::KEY_DEFINITION, $normalized, 'json');

        return $this->present($record->fresh(), $normalized);
    }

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
     * @param  array<string, mixed>  $data
     * @return array<string, array{value: mixed, type: string}>
     */
    public function validateData(
        Record|int|string|array $template,
        array $data,
        PluginScope $scope = PluginScope::Global,
        int|string|null $scopeId = null,
    ): array {
        $scopeId = $this->normalizeScopeId($scope, $scopeId);
        $this->authorize('frameworks.apply', $scope, $scopeId);

        $record = $this->resolveTemplate($template);
        $this->assertUsableInScope($record, $scope, $scopeId);

        return $this->validateValues($this->definition($record), $data);
    }

    /**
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
    ): Record {
        $scopeId = $this->normalizeScopeId($scope, $scopeId);
        $this->authorize('frameworks.apply', $scope, $scopeId);

        $anchor = $this->resolveTemplate($template);
        $this->assertUsableInScope($anchor, $scope, $scopeId);

        $definition = $this->definition($anchor);
        $normalized = $this->validateValues($definition, $data);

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

        return DB::transaction(function () use ($anchor, $definition, $normalized, $title, $note, $project): Record {
            $record = Record::create([
                'title' => $title === '' ? null : $title,
                'note' => $note === '' ? null : $note,
            ]);

            if ($project) {
                $record->projects()->attach($project->id);
            }

            $this->writeValues($record, $definition, $anchor, $normalized);

            return $record->fresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function applyToRecord(
        Record $record,
        Record|int|string|array $template,
        array $data,
        PluginScope $scope = PluginScope::Global,
        int|string|null $scopeId = null,
        bool $logHistory = true,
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

        $definition = $this->definition($anchor);
        $before = $record->historySnapshot();

        $existing = [];
        foreach ($definition['fields'] as $field) {
            $existing[$field['key']] = $record->getValue($field['key']);
        }

        $normalized = $this->validateValues($definition, $data, $existing);

        return DB::transaction(function () use ($record, $definition, $anchor, $normalized, $before, $logHistory): Record {
            $this->writeValues($record, $definition, $anchor, $normalized);
            $fresh = $record->fresh();

            if ($logHistory) {
                $fresh->logChanges($before, 'framework_applied');
            }

            return $fresh;
        });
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
     * @return array<int, array{value: mixed, count: int}>
     */
    public function suggestedValues(
        Record|int|string|array $template,
        string $key,
        int $limit = 5,
        PluginScope $scope = PluginScope::Global,
        int|string|null $scopeId = null,
    ): array {
        $scopeId = $this->normalizeScopeId($scope, $scopeId);
        $this->authorizeAny(['frameworks.read', 'frameworks.apply'], $scope, $scopeId);

        if ($limit < 1 || $limit > 50) {
            throw new InvalidArgumentException('Limit must be between 1 and 50.');
        }

        if ($key === '' || mb_strlen($key) > 100 || str_contains($key, "\0") || str_starts_with($key, '__')) {
            throw new InvalidArgumentException('Invalid field key.');
        }

        $anchor = $this->resolveTemplate($template);
        $this->assertUsableInScope($anchor, $scope, $scopeId);

        $definition = $this->definition($anchor);
        $field = $this->fieldByKey($definition, $key);

        if (! $field && $definition['mode'] === 'strict') {
            throw new InvalidArgumentException("Field [{$key}] is not defined in this template.");
        }

        $recordIds = RecordValue::query()
            ->where('plugin_slug', self::PLUGIN)
            ->where('key', self::KEY_APPLIED_TEMPLATE)
            ->where('value_string', $anchor->uuid)
            ->pluck('record_id')
            ->unique()
            ->values()
            ->all();

        if ($recordIds === []) {
            return [];
        }

        $rows = RecordValue::query()
            ->core()
            ->whereIn('record_id', $recordIds)
            ->whereNull('parent_id')
            ->where('key', $key)
            ->whereHas('record')
            ->get();

        $counts = [];

        foreach ($rows as $row) {
            $value = $row->typedValue();

            if ($value === null) {
                continue;
            }

            $display = $this->displayValue($value, $field['type'] ?? null);
            $signature = json_encode($display, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

            if (! isset($counts[$signature])) {
                $counts[$signature] = ['value' => $display, 'count' => 0];
            }

            $counts[$signature]['count']++;
        }

        $items = array_values($counts);

        usort($items, function (array $a, array $b): int {
            $byCount = $b['count'] <=> $a['count'];

            if ($byCount !== 0) {
                return $byCount;
            }

            return strcmp(
                json_encode($a['value'], JSON_UNESCAPED_UNICODE),
                json_encode($b['value'], JSON_UNESCAPED_UNICODE),
            );
        });

        return array_slice($items, 0, $limit);
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $existing
     * @return array<string, array{value: mixed, type: string}>
     */
    private function validateValues(array $definition, array $input, array $existing = []): array
    {
        foreach (array_keys($input) as $rawKey) {
            if (! is_string($rawKey)) {
                throw new InvalidArgumentException('Field keys must be strings.');
            }
        }

        $fields = [];

        foreach ($definition['fields'] as $field) {
            $fields[$field['key']] = $field;
        }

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

        foreach ($fields as $field) {
            $key = $field['key'];
            $label = $field['label'];
            $hasInput = array_key_exists($key, $input);
            $hasExisting = array_key_exists($key, $existing);

            if (! $hasInput) {
                if ($field['required'] && (! $hasExisting || $this->isEmpty($existing[$key]))) {
                    $errors[$key][] = "فیلد «{$label}» الزامی است.";
                }

                continue;
            }

            $value = $input[$key];

            if ($this->isEmpty($value)) {
                if ($field['required']) {
                    $errors[$key][] = "فیلد «{$label}» الزامی است.";

                    continue;
                }

                $normalized[$key] = ['value' => null, 'type' => $field['type']];

                continue;
            }

            [$ok, $casted, $error] = $this->normalizeValue($field, $value);

            if (! $ok) {
                $errors[$key][] = $error;

                continue;
            }

            $normalized[$key] = ['value' => $casted, 'type' => $field['type']];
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

        if (is_int($casted) || is_float($casted)) {
            if ($field['min'] !== null && $casted < $field['min']) {
                return [false, null, "مقدار فیلد «{$label}» نباید کمتر از {$field['min']} باشد."];
            }

            if ($field['max'] !== null && $casted > $field['max']) {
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

        if (! is_string($value) || trim($value) === '') {
            return [false, null, 'تاریخ و زمان معتبر نیست.'];
        }

        try {
            return [true, Carbon::parse($value), null];
        } catch (Throwable) {
            return [false, null, 'تاریخ و زمان معتبر نیست.'];
        }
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
     * @param  array<string, mixed>  $definition
     * @param  array<string, array{value: mixed, type: string}>  $normalized
     */
    private function writeValues(Record $record, array $definition, Record $anchor, array $normalized): void
    {
        foreach ($normalized as $key => $entry) {
            $type = $entry['type'] === 'auto' ? 'auto' : $entry['type'];
            $record->setValue($key, $entry['value'], $type);
        }

        $this->data->set($record, self::PLUGIN, self::KEY_APPLIED_TEMPLATE, $anchor->uuid, 'string');
        $this->data->set($record, self::PLUGIN, self::KEY_APPLIED_AT, Carbon::now(), 'datetime');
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

            if (isset($keys[$field['key']])) {
                throw new InvalidArgumentException("کلید فیلد «{$field['key']}» تکراری است.");
            }

            $keys[$field['key']] = true;
            $fields[] = $field;
        }

        $reminder = $this->normalizeReminderConfig($definition['reminder'] ?? [], $fields);

        return [
            'name' => $name,
            'description' => $description,
            'mode' => $mode,
            'fields' => $fields,
            'reminder' => $reminder,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $fields
     * @return array{enabled: bool, due_field: string|null, days_before: int, interval_days: int, message: string|null, show_me: bool}
     */
    private function normalizeReminderConfig(mixed $raw, array $fields): array
    {
        $raw = is_array($raw) ? $raw : [];

        $enabled = (bool) ($raw['enabled'] ?? false);
        $dueField = isset($raw['due_field']) && is_string($raw['due_field']) ? trim($raw['due_field']) : null;
        $dueField = $dueField === '' ? null : $dueField;

        $daysBefore = isset($raw['days_before']) && is_numeric($raw['days_before'])
            ? (int) $raw['days_before']
            : 7;
        $daysBefore = max(0, min($daysBefore, 365));

        $interval = isset($raw['interval_days']) && is_numeric($raw['interval_days'])
            ? (int) $raw['interval_days']
            : 1;
        $interval = max(1, min($interval, 365));

        $message = isset($raw['message']) && is_string($raw['message']) && trim($raw['message']) !== ''
            ? mb_substr(trim($raw['message']), 0, 1000)
            : null;

        $showMe = array_key_exists('show_me', $raw) ? (bool) $raw['show_me'] : true;

        if ($enabled) {
            if ($dueField === null) {
                throw new InvalidArgumentException('برای یادآور خودکار چهارچوب، فیلد سررسید را انتخاب کنید.');
            }

            $due = null;
            foreach ($fields as $field) {
                if ($field['key'] === $dueField) {
                    $due = $field;
                    break;
                }
            }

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

        $pattern = $field['pattern'] ?? null;

        if ($pattern !== null && $pattern !== '') {
            if (! is_string($pattern)) {
                throw new InvalidArgumentException("الگوی فیلد «{$key}» باید متن باشد.");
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

        $min = $this->normalizeNumber($field['min'] ?? null, $key, 'min');
        $max = $this->normalizeNumber($field['max'] ?? null, $key, 'max');

        if ($min !== null && $max !== null && $min > $max) {
            throw new InvalidArgumentException("محدوده min و max فیلد «{$key}» معتبر نیست.");
        }

        $minLength = $this->normalizeLength($field['min_length'] ?? null, $key, 'min_length');
        $maxLength = $this->normalizeLength($field['max_length'] ?? null, $key, 'max_length');

        if ($minLength !== null && $maxLength !== null && $minLength > $maxLength) {
            throw new InvalidArgumentException("محدوده min_length و max_length فیلد «{$key}» معتبر نیست.");
        }

        if ($type === 'string' && $maxLength !== null && $maxLength > 255) {
            throw new InvalidArgumentException("طول max_length فیلد متنی «{$key}» نباید بیشتر از ۲۵۵ باشد.");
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
        ];
    }

    private function normalizeNumber(mixed $value, string $key, string $name): int|float|null
    {
        if ($value === null) {
            return null;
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

        if (is_string($value) && ctype_digit($value) && $value !== '') {
            return (int) $value;
        }

        throw new InvalidArgumentException("مقدار {$name} فیلد «{$key}» باید عدد صحیح نامنفی باشد.");
    }

    private function compilePattern(string $pattern): string
    {
        foreach (['~', '#', '%', '!', '@', ';'] as $delimiter) {
            if (! str_contains($pattern, $delimiter)) {
                return $delimiter.$pattern.$delimiter.'u';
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

    /**
     * @param  array<string, mixed>  $definition
     * @return array<string, mixed>|null
     */
    private function fieldByKey(array $definition, string $key): ?array
    {
        foreach ($definition['fields'] as $field) {
            if ($field['key'] === $key) {
                return $field;
            }
        }

        return null;
    }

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

        if (! is_int($scopeId) && ! (is_string($scopeId) && ctype_digit($scopeId))) {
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
