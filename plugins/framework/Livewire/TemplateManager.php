<?php

namespace Plugins\Framework\Livewire;

use App\Core\Plugins\PluginManager;
use App\Enums\PluginScope;
use App\Models\Team;
use App\Support\TeamContext;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Plugins\Framework\Concerns\EnsuresTeamFramework;
use Plugins\Framework\FrameworkService;
use Throwable;

#[Layout('layouts.app')]
#[Title('چهارچوب‌ها')]
class TemplateManager extends Component
{
    use EnsuresTeamFramework;

    public const FIELD_LABELS = [
        'string' => 'متن کوتاه', 'text' => 'متن بلند', 'integer' => 'عدد صحیح', 'decimal' => 'عدد اعشاری',
        'boolean' => 'بله/خیر', 'date' => 'تاریخ', 'datetime' => 'تاریخ و زمان', 'json' => 'JSON',
    ];

    #[Locked]
    public ?Team $team = null;

    #[Locked]
    public string $accessError = '';

    public string $formError = '';

    /**
     * @var array<int, array<string, mixed>>
     */
    #[Locked]
    public array $templates = [];

    #[Locked]
    public ?int $editingId = null;

    public string $name = '';

    public string $description = '';

    public string $mode = 'loose';

    /**
     * @var array<int, array<string, mixed>>
     */
    public array $fields = [];

    /** @var list<string> */
    public array $statuses = [];

    public string $initialStatus = '';

    /** @var array<int, list<string>> */
    public array $transitions = [];

    public bool $reminderEnabled = false;

    public string $reminderDueField = '';

    public int $reminderDaysBefore = 7;

    public int $reminderIntervalDays = 1;

    public string $reminderMessage = '';

    public bool $reminderShowMe = true;

    /** @var list<string> */
    public array $reminderStatuses = [];

    /** @var list<array<string, mixed>> */
    public array $additionalReminders = [];

    public bool $showDeleteModal = false;

    #[Locked]
    public ?int $deletingId = null;

    public function mount(): void
    {
        $team = TeamContext::resolve();

        abort_if(! $team, 403);

        $this->team = $team;
        $this->accessError = $this->ensureTeamFrameworkAccess($team, ['frameworks.read']);

        $this->resetForm();
        $this->loadTemplates();
    }

    public function hydrate(): void
    {
        Gate::authorize('view', $this->team);
    }

    private function loadTemplates(): void
    {
        if (! $this->team || $this->accessError !== '') {
            $this->templates = [];

            return;
        }

        try {
            $this->templates = app(FrameworkService::class)->listTemplates(
                PluginScope::Team,
                $this->team->id,
            );
        } catch (Throwable $exception) {
            $this->templates = [];
            $this->accessError = $exception->getMessage();
        }
    }

    public function addField(): void
    {
        $this->fields[] = $this->emptyField();
    }

    public function addStatus(): void
    {
        $this->statuses[] = '';
        $this->transitions[] = [];
    }

    public function removeStatus(int $index): void
    {
        $removed = $this->statuses[$index] ?? null;
        if ($removed === null) {
            return;
        }
        array_splice($this->statuses, $index, 1);
        array_splice($this->transitions, $index, 1);
        if ($removed === $this->initialStatus) {
            $this->initialStatus = '';
        }
        $this->updatedStatuses();
    }

    public function updatedStatuses(): void
    {
        if (! in_array($this->initialStatus, $this->statuses, true)) {
            $this->initialStatus = '';
        }
        $this->transitions = array_map(fn (array $targets): array => array_values(array_intersect($targets, $this->statuses)), $this->transitions);
        $this->reminderStatuses = array_values(array_intersect($this->reminderStatuses, $this->statuses));
        foreach ($this->additionalReminders as $index => $reminder) {
            $this->additionalReminders[$index]['statuses'] = array_values(array_intersect($reminder['statuses'] ?? [], $this->statuses));
        }
    }

    public function addReminder(): void
    {
        $defaults = $this->teamDefaults();
        $this->additionalReminders[] = [
            'due_field' => '', 'days_before' => $defaults['days_before'], 'interval_days' => $defaults['interval_days'], 'message' => '', 'statuses' => [],
        ];
    }

    public function removeReminder(int $index): void
    {
        if (isset($this->additionalReminders[$index])) {
            array_splice($this->additionalReminders, $index, 1);
        }
    }

    public function removeField(int $index): void
    {
        unset($this->fields[$index]);
        $this->fields = array_values($this->fields);

        if ($this->fields === []) {
            $this->addField();
        }
    }

    /** @return array{default_mode: string, days_before: int, interval_days: int} */
    private function teamDefaults(): array
    {
        $settings = $this->accessError === ''
            ? app(PluginManager::class)->activationFor('framework', PluginScope::Team, $this->team->id)?->settings : [];

        return [
            'default_mode' => ($settings['default_mode'] ?? '') === 'strict' ? 'strict' : 'loose',
            'days_before' => min(365, max(0, (int) ($settings['days_before'] ?? 7))),
            'interval_days' => min(365, max(1, (int) ($settings['interval_days'] ?? 1))),
        ];
    }

    public function resetForm(): void
    {
        $defaults = $this->teamDefaults();
        $this->editingId = null;
        $this->name = '';
        $this->description = '';
        $this->mode = $defaults['default_mode'];
        $this->formError = '';
        $this->fields = [$this->emptyField()];
        $this->statuses = [];
        $this->initialStatus = '';
        $this->transitions = [];
        $this->reminderEnabled = false;
        $this->reminderDueField = '';
        $this->reminderDaysBefore = $defaults['days_before'];
        $this->reminderIntervalDays = $defaults['interval_days'];
        $this->reminderMessage = '';
        $this->reminderShowMe = true;
        $this->reminderStatuses = [];
        $this->additionalReminders = [];
    }

    public function edit(int $id): void
    {
        Gate::authorize('update', $this->team);
        $template = $this->findTemplate($id);

        if (! $template || ! $this->isManagedTemplate($template)) {
            return;
        }

        $this->editingId = $id;
        $this->name = (string) ($template['name'] ?? '');
        $this->description = (string) ($template['description'] ?? '');
        $this->mode = (string) ($template['mode'] ?? 'loose');
        $this->formError = '';
        $this->fields = [];
        $this->statuses = $template['workflow']['statuses'];
        $this->initialStatus = $template['workflow']['initial'] ?? '';
        $this->transitions = array_map(fn (string $status): array => array_values($template['workflow']['transitions'][$status] ?? []), $this->statuses);

        foreach ($template['fields'] ?? [] as $field) {
            $this->fields[] = [
                'key' => (string) ($field['key'] ?? ''),
                'label' => (string) ($field['label'] ?? ''),
                'type' => (string) ($field['type'] ?? 'string'),
                'required' => (bool) ($field['required'] ?? false),
                'pattern' => (string) ($field['pattern'] ?? ''),
                'allowed' => implode('، ', array_map(
                    fn (mixed $value): string => is_bool($value) ? ($value ? 'true' : 'false') : (string) $value,
                    $field['allowed'] ?? [],
                )),
                'min' => in_array($field['type'], ['string', 'text'], true) ? '' : (string) $field['min'],
                'max' => in_array($field['type'], ['string', 'text'], true) ? '' : (string) $field['max'],
                'min_length' => $field['min_length'] === null ? '' : (string) $field['min_length'],
                'max_length' => $field['max_length'] === null ? '' : (string) $field['max_length'],
                'visible_if' => $field['visible_if'] ?? $this->emptyField()['visible_if'],
                'required_if' => $field['required_if'] ?? $this->emptyField()['required_if'],
            ];
        }

        if ($this->fields === []) {
            $this->addField();
        }

        $reminder = is_array($template['reminder'] ?? null) ? $template['reminder'] : [];
        $this->reminderEnabled = (bool) ($reminder['enabled'] ?? false);
        $this->reminderDueField = (string) ($reminder['due_field'] ?? '');
        $this->reminderDaysBefore = max(0, (int) ($reminder['days_before'] ?? 7));
        $this->reminderIntervalDays = max(1, (int) ($reminder['interval_days'] ?? 1));
        $this->reminderMessage = (string) ($reminder['message'] ?? '');
        $this->reminderShowMe = (bool) ($reminder['show_me'] ?? true);
        $this->reminderStatuses = $reminder['statuses'] ?? [];
        $this->additionalReminders = [];
        foreach (array_slice($template['reminders'], 1) as $config) {
            $this->additionalReminders[] = $config + ['statuses' => []];
        }
    }

    /**
     * @return array<string, string>
     */
    public function reminderDueFieldOptions(): array
    {
        $options = [];

        foreach ($this->fields as $field) {
            $key = trim((string) ($field['key'] ?? ''));

            if ($key === '') {
                continue;
            }

            if (in_array((string) ($field['type'] ?? 'string'), ['date', 'datetime'], true)) {
                $label = trim((string) ($field['label'] ?? ''));
                $options[$key] = $label !== '' ? "{$label} ({$key})" : $key;
            }
        }

        return $options;
    }

    public function save(): void
    {
        Gate::authorize('update', $this->team);
        if (! $this->team || $this->accessError !== '') {
            return;
        }

        $this->formError = '';

        try {
            $service = app(FrameworkService::class);
            $definition = $this->definition();

            if ($this->editingId !== null) {
                $service->updateTemplate(
                    $this->editingId,
                    $definition,
                    PluginScope::Team,
                    $this->team->id,
                );
                Flux::toast(variant: 'success', text: 'چهارچوب به‌روزرسانی شد.');
            } else {
                $service->createTemplate($definition, PluginScope::Team, $this->team->id);
                Flux::toast(variant: 'success', text: 'چهارچوب ساخته شد.');
            }

            $this->resetForm();
            $this->loadTemplates();
        } catch (ValidationException $exception) {
            $this->formError = collect($exception->errors())->flatten()->first() ?? 'اطلاعات چهارچوب معتبر نیست.';
        } catch (InvalidArgumentException $exception) {
            $this->formError = $exception->getMessage();
        } catch (Throwable $exception) {
            report($exception);
            $this->formError = 'ذخیره چهارچوب انجام نشد.';
        }
    }

    /** @return array<string, mixed> */
    private function definition(): array
    {
        $transitions = [];
        foreach ($this->statuses as $index => $status) {
            $transitions[trim($status)] = $this->transitions[$index] ?? [];
        }
        $reminders = [[
            'enabled' => $this->reminderEnabled,
            'due_field' => trim($this->reminderDueField) ?: null,
            'days_before' => $this->reminderDaysBefore,
            'interval_days' => $this->reminderIntervalDays,
            'message' => trim($this->reminderMessage),
            'show_me' => $this->reminderShowMe,
            'statuses' => $this->reminderStatuses,
        ]];
        if ($this->reminderEnabled) {
            foreach ($this->additionalReminders as $config) {
                $reminders[] = ['enabled' => true] + $config;
            }
        }

        return [
            'name' => trim($this->name),
            'description' => trim($this->description) ?: null,
            'mode' => $this->mode,
            'fields' => $this->buildFieldsPayload(),
            'workflow' => [
                'statuses' => $this->statuses,
                'initial' => $this->initialStatus === '' ? null : $this->initialStatus,
                'transitions' => $transitions,
            ],
            'reminders' => $reminders,
        ];
    }

    public function confirmDelete(int $id): void
    {
        Gate::authorize('update', $this->team);
        $template = $this->findTemplate($id);

        if (! $template || ! $this->isManagedTemplate($template)) {
            return;
        }

        $this->deletingId = $id;
        $this->showDeleteModal = true;
    }

    public function deleteTemplate(): void
    {
        Gate::authorize('update', $this->team);
        $this->showDeleteModal = false;

        if (! $this->team || $this->deletingId === null) {
            return;
        }

        try {
            app(FrameworkService::class)->deleteTemplate(
                $this->deletingId,
                PluginScope::Team,
                $this->team->id,
            );
            Flux::toast(variant: 'success', text: 'چهارچوب حذف شد.');
            $this->deletingId = null;
            $this->loadTemplates();
        } catch (Throwable $exception) {
            Flux::toast(variant: 'danger', text: $exception->getMessage());
        }
    }

    /** @param  array<string, mixed>  $template */
    public function isManagedTemplate(array $template): bool
    {
        return ($template['scope_type'] ?? null) === PluginScope::Team->value
            && (string) ($template['scope_id'] ?? '') === (string) ($this->team->id ?? '');
    }

    public function render(): View
    {
        return view()->file(dirname(__DIR__).'/resources/views/livewire/template-manager.blade.php', [
            'canManage' => Gate::allows('update', $this->team),
            'fieldLabels' => self::FIELD_LABELS,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyField(): array
    {
        return [
            'key' => '',
            'label' => '',
            'type' => 'string',
            'required' => false,
            'pattern' => '',
            'allowed' => '',
            'min' => '',
            'max' => '',
            'min_length' => '',
            'max_length' => '',
            'visible_if' => ['field' => '', 'operator' => 'equals', 'value' => ''],
            'required_if' => ['field' => '', 'operator' => 'equals', 'value' => ''],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function buildFieldsPayload(): array
    {
        $fields = [];

        foreach ($this->fields as $field) {
            $key = trim((string) ($field['key'] ?? ''));

            if ($key === '') {
                continue;
            }

            $allowedRaw = trim((string) ($field['allowed'] ?? ''));
            $allowed = [];

            if ($allowedRaw !== '') {
                foreach (preg_split('/[,\x{060C}\n]+/u', $allowedRaw) ?: [] as $item) {
                    $item = trim($item);

                    if ($item !== '') {
                        $allowed[] = match (($field['type'] ?? '') === 'boolean' ? strtolower($item) : null) {
                            'true' => true,
                            'false' => false,
                            default => $item,
                        };
                    }
                }
            }

            $fields[] = [
                'key' => $key,
                'label' => trim((string) ($field['label'] ?? '')),
                'type' => (string) ($field['type'] ?? 'string'),
                'required' => (bool) ($field['required'] ?? false),
                'pattern' => trim((string) ($field['pattern'] ?? '')),
                'allowed' => $allowed,
                'min' => $this->nullableNumber($field['min'] ?? ''),
                'max' => $this->nullableNumber($field['max'] ?? ''),
                'min_length' => $this->nullableInt($field['min_length'] ?? ''),
                'max_length' => $this->nullableInt($field['max_length'] ?? ''),
                'visible_if' => ! empty($field['visible_if']['field']) ? $field['visible_if'] : null,
                'required_if' => ! ($field['required'] ?? false) && ! empty($field['required_if']['field']) ? $field['required_if'] : null,
            ];
        }

        return $fields;
    }

    private function nullableNumber(mixed $value): mixed
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        if (! is_numeric($value)) {
            return $value;
        }

        return str_contains($value, '.') ? (float) $value : (int) $value;
    }

    private function nullableInt(mixed $value): mixed
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        return ctype_digit($value) ? (int) $value : $value;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findTemplate(int $id): ?array
    {
        foreach ($this->templates as $template) {
            if ((int) ($template['id'] ?? 0) === $id) {
                return $template;
            }
        }

        return null;
    }
}
