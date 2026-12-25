<?php

namespace Plugins\Framework\Livewire;

use App\Enums\PluginScope;
use App\Models\Project;
use App\Models\Record;
use App\Models\Team;
use App\Support\TeamContext;
use DateTimeInterface;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Plugins\Framework\Concerns\EnsuresTeamFramework;
use Plugins\Framework\FrameworkService;
use Plugins\Reminder\Concerns\HandlesReminderForm;
use Plugins\Reminder\ReminderService;
use RuntimeException;
use Throwable;

#[Layout('layouts.app')]
#[Title('ثبت رکورد با چهارچوب')]
class RecordForm extends Component
{
    use EnsuresTeamFramework;
    use HandlesReminderForm;

    public ?Team $team = null;

    public Project $project;

    public ?Record $record = null;

    public string $accessError = '';

    public string $formError = '';

    /**
     * @var array<int, array<string, mixed>>
     */
    public array $templates = [];

    public ?int $templateId = null;

    public string $title = '';

    public string $note = '';

    /**
     * @var array<string, mixed>
     */
    public array $values = [];

    public function mount(Project $project, ?Record $record = null): void
    {
        $team = TeamContext::resolve($project);

        abort_if(! $team, 403);
        abort_if($project->team_id !== $team->id, 404);

        if ($record) {
            abort_unless(
                $project->records()->where('records.id', $record->id)->exists(),
                404,
            );

            $this->record = $record;
            $this->title = $record->title ?? '';
            $this->note = $record->note ?? '';
        }

        $this->team = $team;
        $this->project = $project;
        $this->accessError = $this->ensureTeamFrameworkAccess($team, ['frameworks.read', 'frameworks.apply']);
        $this->loadTemplates();

        if ($this->record && $this->accessError === '') {
            try {
                $applied = app(FrameworkService::class)->appliedTemplate(
                    $this->record,
                    PluginScope::Team,
                    $team->id,
                );

                if ($applied) {
                    $this->templateId = (int) ($applied['id'] ?? 0) ?: null;
                }
            } catch (Throwable) {
                $this->templateId = null;
            }
        }

        if ($this->templates !== [] && $this->templateId === null) {
            $this->templateId = (int) ($this->templates[0]['id'] ?? 0) ?: null;
        }

        if ($this->templateId !== null) {
            $this->resetValues();
        }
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

    public function updatedTemplateId(): void
    {
        $this->formError = '';
        $this->values = [];
        $this->resetValues();
    }

    public function fillValue(string $key, mixed $value): void
    {
        $this->values[$key] = $value;
    }

    public function save(): void
    {
        $this->formError = '';

        if (! $this->team || $this->templateId === null || $this->accessError !== '') {
            $this->formError = 'یک چهارچوب انتخاب کن.';

            return;
        }

        $template = $this->selectedTemplate();

        if (! $template) {
            $this->formError = 'چهارچوب انتخاب‌شده پیدا نشد.';

            return;
        }

        if (mb_strlen($this->title) > 255) {
            $this->addError('title', 'عنوان نباید بیشتر از ۲۵۵ کاراکتر باشد.');
            $this->formError = 'عنوان نباید بیشتر از ۲۵۵ کاراکتر باشد.';

            return;
        }

        $data = [];

        foreach ($template['fields'] ?? [] as $field) {
            $key = (string) ($field['key'] ?? '');
            $type = (string) ($field['type'] ?? 'string');
            $value = $this->values[$key] ?? null;

            if ($type === 'boolean') {
                $data[$key] = (bool) $value;

                continue;
            }

            if ($value === null || (is_string($value) && trim($value) === '')) {
                if ($this->record) {
                    $data[$key] = null;
                }

                continue;
            }

            $data[$key] = $value;
        }

        if ($this->wantsReminder()) {
            $this->validateReminderFields();
        }

        try {
            if ($this->record) {
                $record = DB::transaction(function () use ($data): Record {
                    $before = $this->record->historySnapshot();

                    app(FrameworkService::class)->applyToRecord(
                        $this->record,
                        $this->templateId,
                        $data,
                        PluginScope::Team,
                        $this->team->id,
                        logHistory: false,
                    );

                    $this->record->update([
                        'title' => trim($this->title) === '' ? null : $this->title,
                        'note' => trim($this->note) === '' ? null : $this->note,
                    ]);

                    $fresh = $this->record->fresh();
                    $fresh->logChanges($before, 'framework_applied');

                    return $fresh;
                });

                Flux::toast(variant: 'success', text: 'رکورد به‌روزرسانی شد.');
            } else {
                $record = app(FrameworkService::class)->createRecord(
                    $this->templateId,
                    $data,
                    ['title' => $this->title, 'note' => $this->note],
                    $this->project,
                    PluginScope::Team,
                    $this->team->id,
                );

                Flux::toast(variant: 'success', text: 'رکورد ساخته شد.');
            }

            if ($this->wantsReminder()) {
                $this->persistReminderFor($record);
            } else {
                $this->applyTemplateDefaultReminder($record, $template);
            }

            if (method_exists($this, 'resetReminderForm')) {
                $this->resetReminderForm();
            }

            $this->redirectRoute('projects.records.show', [
                'current_team' => $this->team,
                'project' => $this->project,
                'record' => $record,
            ], navigate: true);
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $key => $messages) {
                $fieldKey = str_starts_with((string) $key, 'title') || str_starts_with((string) $key, 'note')
                    ? (string) $key
                    : 'values.'.$key;
                $this->addError($fieldKey, $messages[0] ?? 'مقدار معتبر نیست.');
            }

            $this->formError = collect($exception->errors())->flatten()->first() ?? 'اطلاعات واردشده معتبر نیست.';
        } catch (InvalidArgumentException|RuntimeException $exception) {
            $this->formError = $exception->getMessage();
        } catch (Throwable) {
            $this->formError = 'ثبت رکورد انجام نشد.';
        }
    }

    /**
     * Apply the automatic reminder configured on a framework template.
     *
     * @param  array<string, mixed>  $template
     */
    private function applyTemplateDefaultReminder(Record $record, array $template): void
    {
        $config = is_array($template['reminder'] ?? null) ? $template['reminder'] : [];

        if (! ($config['enabled'] ?? false)) {
            return;
        }

        $dueField = (string) ($config['due_field'] ?? '');

        if ($dueField === '') {
            return;
        }

        $due = $record->fresh()?->getValue($dueField);

        if ($due === null || $due === '') {
            return;
        }

        try {
            $service = app(ReminderService::class);
            $service->ensureAccessFor($record);
            $dueDate = $due instanceof DateTimeInterface ? $due : Carbon::parse($due);
            $daysBefore = max(0, (int) ($config['days_before'] ?? 7));
            $interval = max(1, (int) ($config['interval_days'] ?? 1));

            $service->scheduleDefault($record, $dueDate, [
                'message' => $config['message'] ?? null,
                'show_me' => (bool) ($config['show_me'] ?? true),
                'pre_notify' => [
                    'enabled' => true,
                    'start' => $dueDate->copy()->subDays($daysBefore)->format('Y-m-d'),
                    'end' => $dueDate->format('Y-m-d'),
                    'interval' => $interval,
                ],
            ]);
        } catch (Throwable) {
            // The record itself is already saved; default reminders can be retried later.
        }
    }

    /**
     * @return array<string, array<int, array{value: mixed, count: int}>>
     */
    #[Computed]
    public function suggestions(): array
    {
        $template = $this->selectedTemplate();

        if (! $template || ! $this->team) {
            return [];
        }

        $result = [];

        foreach ($template['fields'] ?? [] as $field) {
            $key = (string) ($field['key'] ?? '');
            $type = (string) ($field['type'] ?? 'string');

            if ($key === '' || in_array($type, ['boolean', 'json'], true)) {
                continue;
            }

            try {
                $items = app(FrameworkService::class)->suggestedValues(
                    $this->templateId,
                    $key,
                    5,
                    PluginScope::Team,
                    $this->team->id,
                );

                if ($items !== []) {
                    $result[$key] = $items;
                }
            } catch (Throwable) {
                continue;
            }
        }

        return $result;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function selectedTemplate(): ?array
    {
        foreach ($this->templates as $template) {
            if ((int) ($template['id'] ?? 0) === $this->templateId) {
                return $template;
            }
        }

        return null;
    }

    public function render(): View
    {
        return view()->file(dirname(__DIR__).'/resources/views/livewire/record-form.blade.php');
    }

    private function resetValues(): void
    {
        $template = $this->selectedTemplate();
        $this->values = [];

        if (! $template) {
            return;
        }

        foreach ($template['fields'] ?? [] as $field) {
            $key = (string) ($field['key'] ?? '');

            if ($key === '') {
                continue;
            }

            $type = (string) ($field['type'] ?? 'string');
            $value = $this->record?->getValue($key);

            if ($type === 'boolean') {
                $this->values[$key] = (bool) $value;

                continue;
            }

            if ($type === 'date' && $value instanceof DateTimeInterface) {
                $this->values[$key] = $value->format('Y-m-d');

                continue;
            }

            if ($type === 'datetime' && $value instanceof DateTimeInterface) {
                $this->values[$key] = $value->format('Y-m-d\TH:i');

                continue;
            }

            if ($type === 'json' && is_array($value)) {
                $value = json_encode($value, JSON_UNESCAPED_UNICODE);
            }

            $this->values[$key] = $value === null ? '' : $value;
        }
    }
}
