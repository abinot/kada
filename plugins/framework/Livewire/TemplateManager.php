<?php

namespace Plugins\Framework\Livewire;

use App\Enums\PluginScope;
use App\Models\Team;
use App\Support\TeamContext;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Plugins\Framework\Concerns\EnsuresTeamFramework;
use Plugins\Framework\FrameworkService;
use RuntimeException;
use Throwable;

#[Layout('layouts.app')]
#[Title('چهارچوب‌ها')]
class TemplateManager extends Component
{
    use EnsuresTeamFramework;

    public ?Team $team = null;

    public string $accessError = '';

    public string $formError = '';

    /**
     * @var array<int, array<string, mixed>>
     */
    public array $templates = [];

    public ?int $editingId = null;

    public string $name = '';

    public string $description = '';

    public string $mode = 'loose';

    /**
     * @var array<int, array<string, mixed>>
     */
    public array $fields = [];

    public bool $reminderEnabled = false;

    public string $reminderDueField = '';

    public int $reminderDaysBefore = 7;

    public int $reminderIntervalDays = 1;

    public string $reminderMessage = '';

    public bool $reminderShowMe = true;

    public bool $showDeleteModal = false;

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

    public function loadTemplates(): void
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

    public function removeField(int $index): void
    {
        unset($this->fields[$index]);
        $this->fields = array_values($this->fields);

        if ($this->fields === []) {
            $this->addField();
        }
    }

    public function resetForm(): void
    {
        $this->editingId = null;
        $this->name = '';
        $this->description = '';
        $this->mode = 'loose';
        $this->formError = '';
        $this->fields = [$this->emptyField()];
        $this->reminderEnabled = false;
        $this->reminderDueField = '';
        $this->reminderDaysBefore = 7;
        $this->reminderIntervalDays = 1;
        $this->reminderMessage = '';
        $this->reminderShowMe = true;
    }

    public function edit(int $id): void
    {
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
                'min' => $field['min'] === null ? '' : (string) $field['min'],
                'max' => $field['max'] === null ? '' : (string) $field['max'],
                'min_length' => $field['min_length'] === null ? '' : (string) $field['min_length'],
                'max_length' => $field['max_length'] === null ? '' : (string) $field['max_length'],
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
    }

    /**
     * @return array<int, string>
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
        if (! $this->team || $this->accessError !== '') {
            return;
        }

        $this->formError = '';

        $definition = [
            'name' => trim($this->name),
            'description' => trim($this->description) ?: null,
            'mode' => $this->mode,
            'fields' => $this->buildFieldsPayload(),
            'reminder' => [
                'enabled' => $this->reminderEnabled,
                'due_field' => trim($this->reminderDueField) ?: null,
                'days_before' => $this->reminderDaysBefore,
                'interval_days' => $this->reminderIntervalDays,
                'message' => trim($this->reminderMessage) ?: null,
                'show_me' => $this->reminderShowMe,
            ],
        ];

        try {
            $service = app(FrameworkService::class);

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
        } catch (InvalidArgumentException|RuntimeException $exception) {
            $this->formError = $exception->getMessage();
        } catch (Throwable) {
            $this->formError = 'ذخیره چهارچوب انجام نشد.';
        }
    }

    public function confirmDelete(int $id): void
    {
        $template = $this->findTemplate($id);

        if (! $template || ! $this->isManagedTemplate($template)) {
            return;
        }

        $this->deletingId = $id;
        $this->showDeleteModal = true;
    }

    public function deleteTemplate(): void
    {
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

    public function isManagedTemplate(array $template): bool
    {
        return ($template['scope_type'] ?? null) === PluginScope::Team->value
            && (string) ($template['scope_id'] ?? '') === (string) ($this->team?->id ?? '');
    }

    public function render(): View
    {
        return view()->file(dirname(__DIR__).'/resources/views/livewire/template-manager.blade.php');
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
                        $allowed[] = match (strtolower($item)) {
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
                'pattern' => trim((string) ($field['pattern'] ?? '')) ?: null,
                'allowed' => $allowed,
                'min' => $this->nullableNumber($field['min'] ?? ''),
                'max' => $this->nullableNumber($field['max'] ?? ''),
                'min_length' => $this->nullableInt($field['min_length'] ?? ''),
                'max_length' => $this->nullableInt($field['max_length'] ?? ''),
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
