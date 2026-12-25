<?php

use App\Concerns\EditsRecordFields;
use App\Models\Project;
use App\Models\Record;
use App\Models\Team;
use App\Support\TeamContext;
use Flux\Flux;
use Illuminate\Support\Collection;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Plugins\Framework\FrameworkService;
use Plugins\Reminder\Concerns\HandlesReminderForm;

new #[Layout('layouts.app')] #[Title('ویرایش رکورد')] class extends Component
{
    use EditsRecordFields, HandlesReminderForm;

    public Team $team;
    public Project $project;
    public Record $record;

    #[Locked]
    public string $revision;

    #[Locked]
    public bool $usesFramework;

    public function mount(Project $project, Record $record): void
    {
        $this->team = TeamContext::resolve($project);
        $this->project = $project;
        $this->record = $record;
        $this->authorizeForm();
        $this->usesFramework = app(FrameworkService::class)->hasAppliedTemplate($record);
        $this->title = $record->title ?? '';
        $this->note = $record->note ?? '';
        $this->revision = hash('sha256', serialize($record->historySnapshot()));
        if ($this->usesFramework) {
            return;
        }
        $this->loadRows($record->valueTree());
        if ($this->rows === []) {
            $this->addRow();
        }
        $this->loadReminderIntoForm($record);
    }

    protected function loadRows(Collection $nodes, string $path = ''): void
    {
        foreach ($nodes as $node) {
            $this->rows[] = [
                'id' => $node->id, 'parent_id' => $node->parent_id, 'path' => $path,
                'key' => $node->key, 'type' => $node->value_type, 'value' => $node->formValue(),
            ];
            $this->loadRows($node->children, $path.$node->key.'.');
        }
    }

    public function save(): void
    {
        abort_if($this->usesFramework, 403);
        if (! $this->saveForm($this->record)) {
            return;
        }
        Flux::toast(variant: 'success', text: 'رکورد به‌روزرسانی شد.');
        $this->redirectRoute('projects.records.show', [
            'current_team' => $this->team, 'project' => $this->project, 'record' => $this->record,
        ], navigate: true);
    }
};
?>

<div class="space-y-4 p-2 sm:p-4 md:space-y-6 md:p-6">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <flux:heading size="xl">ویرایش رکورد</flux:heading>
            <flux:subheading>{{ $record->title ?: '#'.$record->id }} در «{{ $project->name }}»</flux:subheading>
        </div>
        @if (\Illuminate\Support\Facades\Route::has('framework.records.edit'))
            <flux:button :href="route('framework.records.edit', ['current_team' => $team, 'project' => $project, 'record' => $record])" variant="outline" icon="rectangle-stack" size="sm" wire:navigate>
                ویرایش با چهارچوب
            </flux:button>
        @endif
    </div>
    @if ($usesFramework)
        <flux:text>این رکورد فقط با چهارچوب آن قابل ویرایش است.</flux:text>
    @else
    @error('revision')
        <div role="alert" class="flex flex-wrap items-center justify-between gap-3 rounded-lg bg-amber-50 p-3 text-sm text-amber-900 dark:bg-amber-950 dark:text-amber-100">
            <span>{{ $message }}</span>
            <a class="underline" href="{{ route('projects.records.edit', ['current_team' => $team, 'project' => $project, 'record' => $record]) }}">بارگذاری مجدد</a>
        </div>
    @enderror
    <form wire:submit="save" class="space-y-6">
        @include('pages.projects.records.partials.fields')
        @include('partials.reminder-fields')
        <x-plugin-hook name="records.edit" :context="['project' => $project, 'record' => $record, 'team' => $team]" />
        <div class="flex justify-end gap-2">
            <flux:modal.trigger name="confirm-cancel-edit">
                <flux:button type="button" variant="ghost">انصراف</flux:button>
            </flux:modal.trigger>
            <flux:button type="submit" variant="primary">ذخیره تغییرات</flux:button>
        </div>
    </form>
    @include('pages.projects.records.partials.duplicate-warning')
    <flux:modal name="confirm-cancel-edit" class="max-w-sm">
        <div class="space-y-4">
            <flux:heading size="lg">انصراف از ویرایش</flux:heading>
            <flux:text>تغییرات ذخیره‌نشده از بین می‌روند. مطمئنی؟</flux:text>
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="filled">بمانم</flux:button></flux:modal.close>
                <flux:button variant="danger" :href="route('projects.records.show', ['current_team' => $team, 'project' => $project, 'record' => $record])" wire:navigate>بله، خارج شو</flux:button>
            </div>
        </div>
    </flux:modal>
    @endif
</div>
