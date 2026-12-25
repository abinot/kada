<?php

namespace Plugins\Reminder\Livewire;

use App\Models\Project;
use App\Models\Record;
use App\Models\Team;
use App\Support\TeamContext;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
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

    #[Locked]
    public string $accessError = '';

    public string $formError = '';

    public function mount(Project $project, Record $record): void
    {
        $team = TeamContext::resolve($project);

        abort_if(! $team, 403);
        abort_if($project->team_id !== $team->id, 404);
        Gate::authorize('view', $project);
        abort_unless(
            $project->activeRecords()->where('records.id', $record->id)->exists(),
            404
        );

        $this->team = $team;
        $this->project = $project;
        $this->record = $record;

        if (! Gate::allows('updateRecord', [$project, $record])) {
            $this->accessError = 'دسترسی ویرایش یادآور برای این رکورد ندارید.';

            return;
        }
        try {
            $this->ensureReminderAccessFor($record);
            $this->reminder = app(ReminderService::class)->getReminder($record, $project);
            $this->fillReminderForm($this->reminder);
        } catch (Throwable) {
            $this->accessError = 'یادآور این رکورد در این پروژه در دسترس نیست.';
        }
    }

    public function save(): void
    {
        $this->authorizeWrite();
        $this->validateReminderFields();

        if ($this->wantsReminder() || ($this->reminder['status'] ?? null) === 'done') {
            $this->persistReminderFor($this->record);
        }
        Flux::toast(variant: 'success', text: 'یادآور ذخیره شد.');
    }

    public function complete(ReminderService $service): void
    {
        $this->authorizeWrite();
        $this->reminder = $service->complete($this->record, $this->project);
        $this->fillReminderForm($this->reminder);
        Flux::toast(variant: 'success', text: 'یادآور انجام شد.');
    }

    public function snooze(int $minutes, ReminderService $service): void
    {
        $this->authorizeWrite();
        $this->reminder = $service->snooze($this->record, $minutes, $this->project);
        $this->fillReminderForm($this->reminder);
        Flux::toast(variant: 'success', text: 'یادآور به تعویق افتاد.');
    }

    public function clear(ReminderService $service): void
    {
        $this->authorizeWrite();
        $service->clear($this->record, $this->project);
        $this->resetReminderForm();
        Flux::toast(variant: 'success', text: 'یادآور حذف شد.');
    }

    public function render(): View
    {
        Gate::authorize('view', $this->project);

        return view()->file(dirname(__DIR__).'/resources/views/livewire/reminder-panel.blade.php');
    }

    private function authorizeWrite(): void
    {
        Gate::authorize('view', $this->project);
        Gate::authorize('updateRecord', [$this->project, $this->record]);
        abort_if($this->accessError !== '', 403);
    }
}
