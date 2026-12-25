@php
    $team = $team ?? null;
    $user = auth()->user();
    $isDashboard = $team === null;

    $pluginTeam = $user->teams()->wherePivotIn('role', ['owner', 'admin'])
        ->when($team, fn ($query) => $query->where('teams.id', $team->id))->orderBy('name')->first();
@endphp

<x-layouts::app :title="$isDashboard ? __('میزکارهای من') : ('خانه تیم '.$team->name)">
    <livewire:pages::teams.pending-invitations-modal />

    <div class="flex h-full w-full flex-1 flex-col gap-4 p-3 sm:p-4">
        @if ($isDashboard)
            @include('partials.workspace-tour')
        @endif
        @if ($pluginTeam && \Illuminate\Support\Facades\Route::has('plugins.manager'))
            <div class="flex flex-wrap items-center justify-end gap-2">
                @if ($team)
                    <flux:button :href="route('backups.index', ['current_team' => $team])" size="sm" wire:navigate>پشتیبان‌گیری و بازیابی</flux:button>
                @endif
                <flux:button
                    :href="route('plugins.manager', ['current_team' => $pluginTeam])"
                    variant="outline"
                    icon="puzzle-piece"
                    size="sm"
                    wire:navigate
                >
                    مدیریت افزونه‌ها
                </flux:button>
            </div>
        @endif

        @if ($isDashboard)
            <div class="rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
                <livewire:khoneh.teams-list />
            </div>

            @if (class_exists(\Plugins\Reminder\Livewire\ReminderDashboard::class))
                <livewire:reminder.dashboard />
            @endif

        @else
            <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
                <div>
                    <div class="text-xs text-zinc-500">میزکار</div>
                    <flux:heading size="lg">{{ $team->name }}</flux:heading>
                </div>
                <flux:button
                    :href="route('khoneh.dashboard')"
                    variant="ghost"
                    icon="arrow-right"
                    size="sm"
                    wire:navigate
                >
                    همه میزکارها
                </flux:button>
            </div>

            <div class="relative min-h-[400px] flex-1 rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
                <livewire:khoneh.projects-list :team="$team" :key="'projects-'.$team->uuid" />
            </div>
        @endif
        <x-plugin-hook name="dashboard.sections" :context="['team' => $team]" />
    </div>
</x-layouts::app>
