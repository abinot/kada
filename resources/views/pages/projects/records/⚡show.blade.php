<?php

use App\Models\Project;
use App\Models\Record;
use App\Support\TeamContext;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app')] #[Title('رکورد')] class extends Component
{
    public $team;
    public Project $project;
    public Record $record;

    public function mount(Project $project, Record $record): void
    {
        $this->team = TeamContext::resolve($project ?? null);
        abort_if(! $this->team, 403);
        abort_if($project->team_id !== $this->team->id, 404);

        // رکورد باید از طریق pivot به این پروژه وصل باشد
        abort_unless(
            $project->records()->where('records.id', $record->id)->exists(),
            404
        );

        $this->project = $project;
        $this->record = $record;
    }
};
?>

<div class="p-3 sm:p-4 md:p-6 space-y-4 md:space-y-6">
    <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4">
        <div>
            <flux:heading size="xl">{{ $record->title ?: 'رکورد #'.$record->id }}</flux:heading>
            <flux:subheading>در «{{ $project->name }}»</flux:subheading>
        </div>

        <div class="flex flex-wrap gap-2">
            <flux:button
                :href="route('projects.records.index', ['current_team' => $team, 'project' => $project])"
                variant="ghost"
                icon="arrow-right"
                wire:navigate
            >
                بازگشت
            </flux:button>
            @if (\Illuminate\Support\Facades\Route::has('framework.records.edit'))
                <flux:button
                    :href="route('framework.records.edit', [
                        'current_team' => $team,
                        'project' => $project,
                        'record' => $record,
                    ])"
                    variant="outline"
                    icon="rectangle-stack"
                    wire:navigate
                >
                    ویرایش با چهارچوب
                </flux:button>
            @endif
            @if (\Illuminate\Support\Facades\Route::has('reminder.record'))
                <flux:button
                    :href="route('reminder.record', [
                        'current_team' => $team,
                        'project' => $project,
                        'record' => $record,
                    ])"
                    variant="outline"
                    icon="bell"
                    wire:navigate
                >
                    یادآور
                </flux:button>
            @endif
            <flux:button
                :href="route('projects.records.edit', [
                    'current_team' => $team,
                    'project' => $project,
                    'record' => $record,
                ])"
                variant="primary"
                icon="pencil"
                wire:navigate
            >
                ویرایش
            </flux:button>
        </div>
    </div>

    @if ($record->note)
        <flux:card>
            <flux:heading size="sm">یادداشت</flux:heading>
            <flux:text class="mt-2 whitespace-pre-line">{{ $record->note }}</flux:text>
        </flux:card>
    @endif

    <flux:card>
        <flux:heading size="sm">مقادیر</flux:heading>

        @php
            $roots = $record->rootValues()->with('descendants')->get();
        @endphp

        @if ($roots->isEmpty())
            <flux:text class="mt-2 text-neutral-500">این رکورد مقداری ندارد.</flux:text>
        @else
            <div class="mt-4">
                @include('pages.projects.records.partials.value-tree', [
                    'nodes' => $roots,
                    'level' => 0,
                ])
            </div>
        @endif
    </flux:card>

    <div data-test="record-reminder-section">
        <livewire:reminder.record :project="$project" :record="$record" :key="'record-reminder-'.$record->id" />
    </div>

    @php
        $histories = $record->histories()->with('user')->get();
        $creator = $record->creator;
        $hasCreatorEntry = $histories->contains(fn ($history) => in_array($history->action, ['created', 'imported'], true));
    @endphp

    <x-plugin-hook name="records.show.sections" :context="['record' => $record, 'project' => $project, 'team' => $team]" />

    <flux:card data-test="record-history">
        <flux:heading size="sm">تاریخچه تغییرات</flux:heading>
        <flux:text class="mt-1 text-xs text-neutral-500">
            سازنده و ویرایش‌کنندگان این رکورد به ترتیب زمان.
        </flux:text>

        <div class="mt-4 space-y-4">
            @if (! $hasCreatorEntry && $creator)
                <div class="flex items-start gap-3" data-test="record-history-creator">
                    <div class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-zinc-100 text-xs font-bold text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300">
                        {{ \Illuminate\Support\Str::upper(mb_substr($creator->name, 0, 1)) }}
                    </div>
                    <div class="min-w-0 flex-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="text-sm font-medium">{{ $creator->name }}</span>
                            <flux:badge size="sm" color="green">سازنده</flux:badge>
                            <span class="text-xs text-neutral-400">{{ $record->created_at?->toDateTimeString() }}</span>
                        </div>
                        <div class="mt-0.5 text-xs text-neutral-500">ایجاد رکورد</div>
                    </div>
                </div>
            @endif

            @forelse ($histories as $history)
                <div class="flex items-start gap-3" data-test="record-history-item" data-history-action="{{ $history->action }}">
                    <div class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-zinc-100 text-xs font-bold text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300">
                        {{ \Illuminate\Support\Str::upper(mb_substr($history->user_name ?: 'س', 0, 1)) }}
                    </div>
                    <div class="min-w-0 flex-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="text-sm font-medium">{{ $history->user_name ?: 'سیستم' }}</span>
                            @if (in_array($history->action, ['created', 'imported'], true))
                                <flux:badge size="sm" color="green">سازنده</flux:badge>
                            @endif
                            <span class="text-xs text-neutral-400">{{ $history->created_at?->toDateTimeString() }}</span>
                        </div>
                        <div class="mt-0.5 text-xs text-neutral-500">{{ $history->actionLabel() }}</div>

                        @if (! empty($history->changes))
                            <div class="mt-1.5 space-y-1 text-xs text-neutral-600 dark:text-neutral-400">
                                @foreach ($history->changes as $field => $change)
                                    @if (is_array($change) && array_key_exists('old', $change) && array_key_exists('new', $change))
                                        <div>
                                            <span class="font-medium">{{ $history->changeLabel((string) $field) }}:</span>
                                            <span class="text-neutral-400 line-through">{{ $history->formatChangeValue($change['old']) }}</span>
                                            <span class="mx-1">←</span>
                                            <span>{{ $history->formatChangeValue($change['new']) }}</span>
                                        </div>
                                    @endif
                                @endforeach
                            </div>
                        @endif
                    </div>
                </div>
            @empty
                @if (! $creator)
                    <flux:text class="text-sm text-neutral-500">هنوز تاریخچه‌ای برای این رکورد ثبت نشده است.</flux:text>
                @endif
            @endforelse
        </div>
    </flux:card>

    <flux:card class="text-sm text-neutral-500">
        <div class="flex flex-col gap-2 sm:flex-row sm:justify-between">
            <span class="min-w-0 break-all">شناسه: <code dir="ltr">{{ $record->uuid }}</code></span>
            <span class="shrink-0">ساخته‌شده: {{ $record->created_at->toDateTimeString() }}</span>
        </div>
    </flux:card>
</div>