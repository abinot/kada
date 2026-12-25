<?php

namespace Plugins\Framework\Livewire;

use App\Enums\PluginScope;
use App\Models\Project;
use App\Models\Record;
use App\Models\Team;
use App\Models\User;
use App\Support\TeamContext;
use DateTimeInterface;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Plugins\Framework\Concerns\EnsuresTeamFramework;
use Plugins\Framework\FrameworkService;
use Plugins\Framework\FrameworkWorkflow;
use Plugins\Reminder\Concerns\HandlesReminderForm;
use Throwable;

/** @property-read array<string, array<string, mixed>> $visibleFields */
#[Layout('layouts.app')]
#[Title('ثبت رکورد با چهارچوب')]
class RecordForm extends Component
{
    use EnsuresTeamFramework;
    use HandlesReminderForm;

    #[Locked]
    public ?Team $team = null;

    #[Locked]
    public Project $project;

    #[Locked]
    public ?Record $record = null;

    #[Locked]
    public string $accessError = '';

    public string $formError = '';

    /**
     * @var array<int, array<string, mixed>>
     */
    #[Locked]
    public array $templates = [];

    public ?int $templateId = null;

    #[Locked]
    public ?int $appliedTemplateId = null;

    #[Locked]
    public ?string $currentStatus = null;

    #[Locked]
    public ?int $revision = null;

    public ?string $status = null;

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

        $this->team = $team;
        $this->project = $project;
        $this->record = $record;
        $this->authorizeForm();

        if ($record) {
            $this->revision = $record->histories()->max('id');
            $this->title = $record->title ?? '';
            $this->note = $record->note ?? '';
        }

        $this->accessError = $this->ensureTeamFrameworkAccess($team, ['frameworks.read', 'frameworks.apply']);
        $this->loadTemplates();

        if ($this->record && $this->accessError === '') {
            $service = app(FrameworkService::class);
            $applied = $service->appliedTemplate($this->record, PluginScope::Team, $team->id);
            if ($applied) {
                $this->appliedTemplateId = $this->templateId = $applied['id'];
                $this->currentStatus = $service->status($this->record);
            } elseif ($service->hasAppliedTemplate($this->record)) {
                $this->accessError = 'چهارچوب این رکورد در این تیم در دسترس نیست.';

                return;
            }
        }

        if ($this->templates !== [] && $this->templateId === null) {
            $this->templateId = (int) ($this->templates[0]['id'] ?? 0) ?: null;
        }

        if ($this->templateId !== null) {
            $this->resetValues();
        }
    }

    public function hydrate(): void
    {
        $this->authorizeForm();
    }

    private function authorizeForm(): void
    {
        Gate::authorize('view', $this->project);
        abort_unless($this->team?->id === $this->project->team_id, 404);
        if ($this->record) {
            abort_unless($this->project->activeRecords()->whereKey($this->record->id)->exists(), 404);
            Gate::authorize('updateRecord', [$this->project, $this->record]);
        } else {
            Gate::authorize('createRecord', $this->project);
        }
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

    public function updatedTemplateId(): void
    {
        if ($this->appliedTemplateId !== null && $this->appliedTemplateId !== $this->templateId) {
            $this->templateId = $this->appliedTemplateId;
            $this->formError = 'چهارچوب این رکورد قابل تغییر نیست.';

            return;
        }
        $this->resetValidation();
        $this->formError = '';
        $this->values = [];
        $this->resetValues();
    }

    public function fillValue(string $key, mixed $value): void
    {
        if (isset($this->visibleFields[$key]) && is_scalar($value)) {
            $this->values[$key] = $value;
            unset($this->visibleFields);
        }
    }

    /** @return array<string, array<string, mixed>> */
    #[Computed]
    public function visibleFields(): array
    {
        $template = $this->selectedTemplate();

        return $template ? FrameworkWorkflow::visibleFields($template, $this->values, $this->status) : [];
    }

    /** @return list<string> */
    #[Computed]
    public function statusOptions(): array
    {
        $template = $this->selectedTemplate();

        return $template ? FrameworkWorkflow::options($template['workflow'], $this->currentStatus) : [];
    }

    public function save(): void
    {
        $this->authorizeForm();
        $this->resetValidation();
        $this->formError = '';

        if (! $this->team || $this->templateId === null || $this->accessError !== '') {
            $this->formError = 'یک چهارچوب انتخاب کن.';

            return;
        }

        $template = $this->selectedTemplate();

        if (! $template || ($this->appliedTemplateId !== null && $this->appliedTemplateId !== $this->templateId)) {
            $this->formError = 'چهارچوب انتخاب‌شده پیدا نشد.';

            return;
        }

        if (mb_strlen($this->title) > 255) {
            $this->addError('title', 'عنوان نباید بیشتر از ۲۵۵ کاراکتر باشد.');
            $this->formError = 'عنوان نباید بیشتر از ۲۵۵ کاراکتر باشد.';

            return;
        }

        $keys = array_column($template['fields'], 'key');
        $data = array_intersect_key($this->values, array_flip($keys));
        if (! $this->record) {
            $data = array_filter($data, fn (mixed $value): bool => $value !== null && $value !== '');
        }

        if ($this->wantsReminder()) {
            $this->validateReminderFields();
            $selected = $this->team->members()->whereIn('users.id', $this->recipientIds)->get();
            if (array_diff($this->recipientIds, $selected->modelKeys()) !== [] || $selected->contains(fn (User $user): bool => ! $user->can('view', $this->project))) {
                $this->addError('recipientIds', 'گیرنده باید به این پروژه دسترسی داشته باشد.');

                return;
            }
        }

        try {
            $record = DB::transaction(function () use ($data): Record {
                if ($this->record) {
                    $this->record->refreshForUpdate();
                    if ($this->record->histories()->max('id') !== $this->revision) {
                        throw ValidationException::withMessages(['__status' => 'رکورد در این فاصله تغییر کرده است. صفحه را تازه کنید و دوباره تلاش کنید.']);
                    }
                    $before = $this->record->historySnapshot();

                    $framework = app(FrameworkService::class);
                    $framework->applyToRecord(
                        $this->record,
                        $this->templateId,
                        $data,
                        PluginScope::Team,
                        $this->team->id,
                        logHistory: false,
                        status: $this->status,
                        project: $this->project,
                        manualReminder: $this->wantsReminder(),
                    );

                    $this->record->update([
                        'title' => trim($this->title) === '' ? null : $this->title,
                        'note' => trim($this->note) === '' ? null : $this->note,
                    ]);

                    $record = $this->record->fresh();
                    $record->logChanges($before, 'framework_applied', additionalChanges: FrameworkWorkflow::statusChange(
                        $this->currentStatus, $framework->status($record),
                    ));
                } else {
                    $record = app(FrameworkService::class)->createRecord(
                        $this->templateId,
                        $data,
                        ['title' => $this->title, 'note' => $this->note],
                        $this->project,
                        PluginScope::Team,
                        $this->team->id,
                        status: $this->status,
                        manualReminder: $this->wantsReminder(),
                    );
                }

                if ($this->wantsReminder()) {
                    $this->persistReminderFor($record);
                }

                return $record;
            });

            Flux::toast(variant: 'success', text: $this->record ? 'رکورد به‌روزرسانی شد.' : 'رکورد ساخته شد.');
            $this->resetReminderForm();

            $this->redirectRoute('projects.records.show', [
                'current_team' => $this->team,
                'project' => $this->project,
                'record' => $record,
            ], navigate: true);
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $key => $messages) {
                $fieldKey = match ($key) {
                    '__status' => 'status',
                    '__template' => 'templateId',
                    default => 'values.'.$key,
                };
                $this->addError($fieldKey, $messages[0] ?? 'مقدار معتبر نیست.');
            }

            $this->formError = collect($exception->errors())->flatten()->first() ?? 'اطلاعات واردشده معتبر نیست.';
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (InvalidArgumentException $exception) {
            $this->formError = $exception->getMessage();
        } catch (Throwable $exception) {
            report($exception);
            $this->formError = 'ثبت رکورد انجام نشد.';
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

        $fields = array_filter($this->visibleFields, fn (array $field): bool => $field['allowed'] === [] && ! in_array($field['type'], ['boolean', 'json'], true));
        if ($fields === []) {
            return [];
        }

        try {
            return app(FrameworkService::class)->suggestionsForFields(
                $template, array_keys($fields), 5, PluginScope::Team, $this->team->id, $this->project,
            );
        } catch (InvalidArgumentException|\RuntimeException) {
            return [];
        }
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
        $this->status = $this->currentStatus ?? $template['workflow']['initial'] ?? null;

        if (! $template) {
            return;
        }

        $existing = $this->record ? FrameworkService::values($this->record) : [];
        foreach ($template['fields'] ?? [] as $field) {
            $key = (string) ($field['key'] ?? '');

            if ($key === '') {
                continue;
            }

            $type = (string) ($field['type'] ?? 'string');
            $value = $existing[$key] ?? null;

            if ($type === 'boolean') {
                $this->values[$key] = $field['required'] || $field['required_if']
                    ? ($value === null ? '' : (string) (int) $value)
                    : (bool) $value;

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
