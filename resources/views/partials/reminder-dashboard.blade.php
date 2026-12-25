<div dir="rtl" class="w-full" wire:poll.60s.visible>
    @if ($items !== [])
        <section class="rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900 p-4 sm:p-5 space-y-4" data-test="reminder-dashboard">
            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                <div class="flex flex-wrap items-center gap-2">
                    <flux:icon name="bell-alert" class="size-5 text-amber-500" />
                    <flux:heading size="lg">یادآورهای من</flux:heading>
                    <flux:badge size="sm" color="amber">{{ number_format($total) }} در انتظار</flux:badge>
                </div>
                <flux:text class="text-xs text-zinc-500">یادآورهای سررسیدشده و نزدیک برای میزکارهای شما</flux:text>
            </div>

            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($items as $item)
                    <a
                        wire:key="reminder-{{ $item['record']->id }}"
                        href="{{ route('projects.records.show', ['current_team' => $item['project']->team, 'project' => $item['project'], 'record' => $item['record']]) }}"
                        wire:navigate
                        class="block rounded-lg border border-zinc-200 dark:border-zinc-700 p-3 hover:bg-zinc-50 dark:hover:bg-zinc-800/50 transition"
                    >
                        <div class="flex items-start justify-between gap-2">
                            <span class="font-medium text-sm truncate">{{ $item['record']->title ?: 'رکورد #'.$item['record']->id }}</span>
                            <flux:icon name="arrow-up-left" class="size-4 text-zinc-400 shrink-0" />
                        </div>
                        <flux:text class="mt-2 text-sm text-zinc-600 dark:text-zinc-300 line-clamp-2">
                            {{ $item['message'] ?: 'یادآوری سررسید' }}
                        </flux:text>
                        <div class="mt-2 flex flex-wrap items-center gap-2 text-xs text-zinc-500">
                            <flux:badge size="sm" color="zinc">{{ $item['project']->team->name }}</flux:badge>
                            <span>{{ $item['project']->name }}</span>
                            @if ($item['recurrence'] !== 'none')
                                <span>{{ \Plugins\Reminder\ReminderSchedule::FREQUENCIES[$item['recurrence']] }}</span>
                            @endif
                            @if ($item['due_at'] instanceof \DateTimeInterface)
                                <span class="ms-auto font-medium text-amber-600 dark:text-amber-400">
                                    <bdi>{{ $item['due_at']->format('Y-m-d H:i') }} {{ $item['timezone'] }}</bdi>
                                </span>
                            @endif
                        </div>
                    </a>
                @endforeach
            </div>

            @if ($hasMore)
                <div class="flex justify-center">
                    <flux:button type="button" size="sm" variant="outline" wire:click="loadMore">
                        نمایش یادآورهای بیشتر
                    </flux:button>
                </div>
            @endif
        </section>
    @endif
</div>
