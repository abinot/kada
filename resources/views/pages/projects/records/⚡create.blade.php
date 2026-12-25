<?php

use App\Concerns\EditsRecordFields;
use App\Models\Project;
use App\Models\Team;
use App\Support\TeamContext;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Plugins\Reminder\Concerns\HandlesReminderForm;

new #[Layout('layouts.app')] #[Title('رکورد جدید')] class extends Component
{
    use EditsRecordFields, HandlesReminderForm;

    public Team $team;
    public Project $project;
    public bool $showPostSaveModal = false;

    #[Locked]
    public ?int $savedRecordId = null;

    public string $afterSave = 'list';

    public function mount(Project $project): void
    {
        $this->team = TeamContext::resolve($project);
        $this->project = $project;
        $this->authorizeForm();
        $this->addRow();
    }

    #[Computed]
    public function suggestedKeys(): array
    {
        return $this->project->keyFrequency(12);
    }

    public function pickKey(string $key): void
    {
        foreach ($this->rows as $i => $row) {
            if ($row['key'] === '') {
                $this->rows[$i]['key'] = $key;
                return;
            }
        }

        $this->rows[] = ['key' => $key, 'value' => '', 'type' => 'string'];
    }

    public function save(): void
    {
        $record = $this->saveForm();
        if (! $record) {
            return;
        }
        Flux::toast(variant: 'success', text: 'رکورد ساخته شد.');
        $this->savedRecordId = $record->id;
        $this->afterSave = 'list';
        $this->showPostSaveModal = true;
    }

    public function continueAfterSave(): void
    {
        $this->showPostSaveModal = false;
        if ($this->afterSave === 'stay' && $this->savedRecordId !== null) {
            $record = $this->project->activeRecords()->whereKey($this->savedRecordId)->firstOrFail();
            $this->redirectRoute('projects.records.show', [
                'current_team' => $this->team, 'project' => $this->project, 'record' => $record->uuid,
            ], navigate: true);
            return;
        }

        if ($this->afterSave === 'new') {
            $this->reset(['savedRecordId', 'title', 'note', 'rows', 'uploads', 'relationSearch']);
            $this->resetReminderForm();
            $this->addRow();
            Flux::toast(variant: 'success', text: 'فرم برای ثبت رکورد جدید آماده است.');
            return;
        }

        $this->redirectRoute('projects.records.index', [
            'current_team' => $this->team, 'project' => $this->project,
        ], navigate: true);
    }
};
?>

<div class="w-full space-y-4 md:space-y-6">
    <div>
        <flux:heading size="xl">رکورد جدید</flux:heading>
        <flux:subheading>افزودن به «{{ $project->name }}»</flux:subheading>
    </div>

    @if (! empty($this->suggestedKeys))
        <flux:card>
            <flux:heading size="sm">کلیدهای پرتکرار در این پروژه</flux:heading>
            <flux:text class="mt-1 text-sm text-neutral-500">روی هر کلید بزن تا در اولین ردیف خالی اضافه شود.</flux:text>
            <div class="mt-3 flex flex-wrap gap-2">
                @foreach ($this->suggestedKeys as $key => $count)
                    <flux:button wire:key="suggestion-{{ $loop->index }}" type="button" size="sm" variant="outline" wire:click="pickKey(@js((string) $key))">
                        {{ $key }} <span class="text-xs text-neutral-400">({{ $count }})</span>
                    </flux:button>
                @endforeach
            </div>
        </flux:card>
    @endif

    <form wire:submit="save" class="space-y-6">
        @include('pages.projects.records.partials.fields')
        @include('partials.reminder-fields')
        <x-plugin-hook name="records.create.form" :context="['project' => $project, 'team' => $team]" />
        <div class="flex justify-end gap-2">
            <flux:modal.trigger name="confirm-cancel-create">
                <flux:button type="button" variant="ghost">انصراف</flux:button>
            </flux:modal.trigger>
            <flux:button type="submit" variant="primary">ذخیره</flux:button>
        </div>
    </form>

    @include('pages.projects.records.partials.duplicate-warning')
    <flux:modal name="post-save-choice" wire:model="showPostSaveModal" class="max-w-md">
        <div class="space-y-4">
            <flux:heading size="lg">رکورد ثبت شد</flux:heading>
            <flux:radio.group wire:model="afterSave" label="بعد از ثبت کجا بروم؟">
                <flux:radio value="stay" label="ماندن در همین رکورد" description="مشاهده رکوردی که تازه ثبت شد" />
                <flux:radio value="new" label="آماده‌سازی برای ثبت رکورد جدید" description="فرم خالی می‌شود تا سریع رکورد بعدی را بنویسی" />
                <flux:radio value="list" label="رفتن به فهرست رکوردهای پروژه" description="گزینه پیش‌فرض" />
            </flux:radio.group>
            <div class="flex justify-end">
                <flux:button type="button" variant="primary" wire:click="continueAfterSave">ادامه</flux:button>
            </div>
        </div>
    </flux:modal>
    <flux:modal name="confirm-cancel-create" class="max-w-sm">
        <div class="space-y-4">
            <flux:heading size="lg">انصراف از ثبت</flux:heading>
            <flux:text>تغییرات ثبت‌نشده از بین می‌روند. مطمئنی؟</flux:text>
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="filled">بمانم</flux:button></flux:modal.close>
                <flux:button variant="danger" :href="route('projects.records.index', ['current_team' => $team, 'project' => $project])" wire:navigate>بله، خارج شو</flux:button>
            </div>
        </div>
    </flux:modal>
</div>
