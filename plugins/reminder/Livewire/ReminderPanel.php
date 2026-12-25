<?php

namespace Plugins\Reminder\Livewire;

use App\Models\Project;
use App\Models\Record;
use App\Models\Team;
use App\Support\TeamContext;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Plugins\Reminder\Concerns\HandlesReminderForm;
use Plugins\Reminder\ReminderService;
use Throwable;

#[Layout('layouts.app')]
#[Title('یادآور رکورد')]
class ReminderPanel extends Component
{
    use HandlesReminderForm;

    public ?Team $team = null;

    public Project $project;

    public Record $record;

    public string $accessError = '';

    public string $formError = '';

    public function mount(Project $project, Record $record): void
    {
        $team = TeamContext::resolve($project);

        abort_if(! $team, 403);
        abort_if($project->team_id !== $team->id, 404);
        abort_unless(
            $project->records()->where('records.id', $record->id)->exists(),
            404
        );

        $this->team = $team;
        $this->project = $project;
        $this->record = $record;

        $this->ensureAccess();

        if ($this->accessError === '') {
            $this->loadReminderIntoForm($record);
        }
    }

    public function save(): void
    {
        $this->formError = '';

        if ($this->accessError !== '') {
            return;
        }

        $this->validateReminderFields();

        try {
            $this->reminder = app(ReminderService::class)->schedule(
                $this->record,
                trim($this->message),
                $this->dueAt,
                $this->reminderOptions(),
            );
            $this->formError = '';
            Flux::toast(variant: 'success', text: 'یادآور ذخیره شد.');
        } catch (Throwable $exception) {
            $this->formError = $exception->getMessage();
            Flux::toast(variant: 'danger', text: 'ذخیره یادآور انجام نشد.');
        }
    }

    public function complete(): void
    {
        if ($this->accessError !== '') {
            return;
        }

        try {
            $this->reminder = app(ReminderService::class)->complete($this->record);
            $this->formError = '';
            Flux::toast(variant: 'success', text: 'یادآور انجام‌شده شد.');
        } catch (Throwable $exception) {
            $this->formError = $exception->getMessage();
        }
    }

    public function clear(): void
    {
        if ($this->accessError !== '') {
            return;
        }

        try {
            app(ReminderService::class)->clear($this->record);
            $this->resetReminderForm();
            $this->formError = '';
            Flux::toast(variant: 'success', text: 'یادآور حذف شد.');
        } catch (Throwable $exception) {
            $this->formError = $exception->getMessage();
        }
    }

    public function render(): View
    {
        return view()->file(dirname(__DIR__).'/resources/views/livewire/reminder-panel.blade.php');
    }

    private function ensureAccess(): void
    {
        if (! $this->team || ! $this->record) {
            $this->accessError = 'دسترسی یادآور ممکن نیست.';

            return;
        }

        try {
            $this->ensureReminderAccessFor($this->record);
        } catch (Throwable) {
            $this->accessError = 'افزونه یادآور روی این نصب در دسترس نیست.';
        }
    }
}
