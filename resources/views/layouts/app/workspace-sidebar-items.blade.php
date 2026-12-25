@php
    $workspaceTeams = auth()->user()?->teams()
        ->with(['projects' => fn ($query) => $query->orderBy('name')])
        ->orderBy('name')
        ->get() ?? collect();

    $mobile = $mobile ?? false;
@endphp

<div class="flex h-full flex-col gap-3 p-3">
    <div class="flex items-center justify-between px-1">
        <div class="text-sm font-semibold text-zinc-700 dark:text-zinc-200">میزکارها</div>
        <flux:badge size="sm" color="zinc">{{ $workspaceTeams->count() }}</flux:badge>
    </div>

    <nav class="flex flex-col gap-1.5" aria-label="میزکارها">
        @forelse ($workspaceTeams as $workspaceTeam)
            <details class="group rounded-lg border border-zinc-200 bg-white/80 dark:border-zinc-700 dark:bg-zinc-800/60">
                <summary class="flex cursor-pointer list-none items-center justify-between gap-2 rounded-lg px-3 py-2 text-sm font-medium text-zinc-700 hover:bg-zinc-100 dark:text-zinc-200 dark:hover:bg-zinc-700/60 [&::-webkit-details-marker]:hidden">
                    <span class="flex min-w-0 items-center gap-2">
                        <flux:icon name="briefcase" class="size-4 shrink-0 text-zinc-400" />
                        <span class="truncate">{{ $workspaceTeam->name }}</span>
                        @if ($workspaceTeam->is_personal)
                            <flux:badge size="sm" color="zinc">شخصی</flux:badge>
                        @endif
                    </span>
                    <flux:icon name="chevron-down" class="size-4 shrink-0 text-zinc-400 transition group-open:rotate-180" />
                </summary>

                <div class="space-y-1 border-t border-zinc-100 px-2 pb-2 pt-2 dark:border-zinc-700/60" aria-label="پروژه‌های {{ $workspaceTeam->name }}">
                    <a
                        href="{{ route('khoneh', ['current_team' => $workspaceTeam->uuid]) }}"
                        @if (request()->route('current_team') === $workspaceTeam->uuid) aria-current="page" @endif
                        class="flex items-center gap-2 rounded-md border border-amber-200 bg-amber-50 px-2.5 py-2 text-sm font-semibold text-amber-900 hover:bg-amber-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-amber-600 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200 dark:hover:bg-amber-500/20"
                    >
                        <flux:icon name="home" class="size-4 shrink-0" />
                        <span class="truncate">خانه تیم {{ $workspaceTeam->name }}</span>
                    </a>

                    @forelse ($workspaceTeam->projects as $workspaceProject)
                        <a
                            href="{{ route('projects.show', ['current_team' => $workspaceTeam->uuid, 'project' => $workspaceProject->uuid]) }}"
                            class="flex items-center gap-2 rounded-md px-2.5 py-1.5 text-sm text-zinc-600 hover:bg-zinc-100 hover:text-zinc-900 dark:text-zinc-300 dark:hover:bg-zinc-700/60 dark:hover:text-white"
                        >
                            <flux:icon name="folder" class="size-4 shrink-0 text-zinc-400" />
                            <span class="truncate">{{ $workspaceProject->name }}</span>
                        </a>
                    @empty
                        <div class="px-2.5 py-1.5 text-xs text-zinc-400">هنوز پروژه‌ای نیست.</div>
                    @endforelse
                </div>
            </details>
        @empty
            <div class="rounded-lg border border-dashed border-zinc-300 p-3 text-sm text-zinc-500 dark:border-zinc-700">
                هنوز میزکاری نداری. از داشبورد یک میزکار بساز.
            </div>
        @endforelse
    </nav>

    <div class="mt-auto space-y-1 border-t border-zinc-200 pt-3 dark:border-zinc-700">
        <a
            href="{{ route('khoneh') }}"
            @if (! $mobile) wire:navigate @endif
            class="flex items-center gap-2 rounded-md px-2.5 py-2 text-sm text-zinc-600 hover:bg-zinc-100 hover:text-zinc-900 dark:text-zinc-300 dark:hover:bg-zinc-700/60"
        >
            <flux:icon name="layout-grid" class="size-4" />
            همه میزکارها
        </a>
        <a
            href="{{ route('teams.index') }}"
            @if (! $mobile) wire:navigate @endif
            class="flex items-center gap-2 rounded-md px-2.5 py-2 text-sm text-zinc-600 hover:bg-zinc-100 hover:text-zinc-900 dark:text-zinc-300 dark:hover:bg-zinc-700/60"
        >
            <flux:icon name="users" class="size-4" />
            مدیریت تیم‌ها
        </a>
    </div>
</div>
