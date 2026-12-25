<?php

use App\Models\Project;
use App\Models\Record;
use App\Models\RecordHistory;
use App\Support\TeamContext;
use Flux\Flux;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Plugins\Framework\FrameworkService;

new #[Layout('layouts.app')] #[Title('رکورد')] class extends Component
{
    public $team;
    public Project $project;
    public Record $record;

    #[Locked]
    public ?int $comparisonId = null;

    public function mount(Project $project, Record $record): void
    {
        $this->team = TeamContext::resolve($project ?? null);
        abort_if(! $this->team, 403);
        abort_if($project->team_id !== $this->team->id, 404);

        $this->project = $project;
        $this->record = $record;
        $this->authorizeRecord();
    }

    public function hydrate(): void
    {
        $this->authorizeRecord();
    }

    protected function authorizeRecord(): void
    {
        abort_unless(auth()->user()?->can('view', $this->project), 403);
        abort_unless($this->project->activeRecords()->whereKey($this->record->id)->exists(), 404);
    }

    public function compareVersion(int $id): void
    {
        $this->comparisonId = $this->comparisonId === $id ? null : $this->record->histories()
            ->whereNotNull('snapshot')->whereKey($id)->firstOrFail()->id;
    }

    #[Computed]
    public function versionDiff(): array
    {
        $version = $this->record->histories()->whereKey($this->comparisonId)->whereNotNull('snapshot')->firstOrFail();

        return RecordHistory::diff($version->snapshot, $this->record->historySnapshot());
    }

    public function restoreVersion(int $id): void
    {
        $this->authorizeRecord();
        $version = $this->record->histories()->whereKey($id)->firstOrFail();
        $version->restoreVersion($this->project, $this->record, auth()->user());
        $this->comparisonId = null;
        unset($this->histories, $this->versionDiff);
        Flux::toast(variant: 'success', text: 'نسخهٔ انتخابی بازیابی شد.');
    }

    #[Computed]
    public function histories(): Collection
    {
        return $this->record->histories()->select(['id', 'action', 'created_at', 'changes', 'user_name'])
            ->selectRaw('snapshot IS NOT NULL AS has_snapshot')->get();
    }

    #[Computed]
    public function relatedRecords(): Collection
    {
        return $this->project->relatedRecords($this->record->values);
    }
};
?>

<div class="p-3 sm:p-4 md:p-6 space-y-4 md:space-y-6">
    @php
        $canEdit = auth()->user()->can('updateRecord', [$project, $record]);
        $canEditFreely = $canEdit && ! app(FrameworkService::class)->hasAppliedTemplate($record);
    @endphp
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
            <x-plugin-hook name="records.actions" :context="['project' => $project, 'record' => $record, 'team' => $team]" />
            @if ($canEdit && \Illuminate\Support\Facades\Route::has('framework.records.edit'))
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
            @if ($canEdit && \Illuminate\Support\Facades\Route::has('reminder.record'))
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
            @if ($canEditFreely)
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
            @endif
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
            $roots = $record->valueTree();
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

    @if ($canEdit)
        <div data-test="record-reminder-section">
            <livewire:reminder.record :project="$project" :record="$record" :key="'record-reminder-'.$record->id" />
        </div>
    @endif
    <livewire:record-discussion :project="$project" :record="$record" />
    <livewire:record-protection :project="$project" :record="$record" />

    @php
        $histories = $this->histories;
        $creator = $record->creator;
        $hasCreatorEntry = $histories->contains(fn ($history) => in_array($history->action, ['created', 'imported'], true));
    @endphp

    <x-plugin-hook name="records.show.sections" :context="['record' => $record, 'project' => $project, 'team' => $team]" />

    <flux:card data-test="record-history">
        <flux:heading size="sm">تاریخچه تغییرات</flux:heading>
        <flux:error name="version" />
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
                <div class="flex items-start gap-3" wire:key="history-{{ $history->id }}" data-test="record-history-item" data-history-action="{{ $history->action }}">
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

                        @if ($history->has_snapshot)
                            <div class="mt-2 flex flex-wrap items-center gap-2">
                                <flux:badge size="sm">نسخه {{ $loop->iteration }}</flux:badge>
                                <flux:button size="sm" variant="ghost" wire:click="compareVersion({{ $history->id }})">{{ $comparisonId === $history->id ? 'نمایش تغییرات این نسخه' : 'مقایسه با وضعیت فعلی' }}</flux:button>
                                @if ($canEditFreely)
                                    <flux:button size="sm" variant="outline" wire:click="restoreVersion({{ $history->id }})" wire:confirm="عنوان، یادداشت و مقادیر به این نسخه برگردند؟">بازیابی این نسخه</flux:button>
                                @endif
                            </div>
                        @endif
                        @php $changes = $comparisonId === $history->id ? $this->versionDiff : $history->changes; @endphp
                        @if ($comparisonId === $history->id)
                            <flux:text class="mt-2 text-xs">{{ $changes ? 'تفاوت این نسخه با وضعیت فعلی' : 'این نسخه با وضعیت فعلی یکسان است.' }}</flux:text>
                        @endif
                        @if (! empty($changes))
                            <div class="mt-1.5 space-y-1 break-words text-xs text-neutral-600 dark:text-neutral-400">
                                @foreach ($changes as $field => $change)
                                    @if (is_array($change) && array_key_exists('old', $change) && array_key_exists('new', $change))
                                        <div wire:key="change-{{ $history->id }}-{{ $loop->index }}">
                                            <span class="font-medium">{{ $history->changeLabel((string) $field) }}:</span>
                                            <del class="text-red-700 dark:text-red-300">{{ $history->formatChangeValue($change['old']) }}</del>
                                            <span class="mx-1">←</span>
                                            <ins class="text-emerald-700 no-underline dark:text-emerald-300">{{ $history->formatChangeValue($change['new']) }}</ins>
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
