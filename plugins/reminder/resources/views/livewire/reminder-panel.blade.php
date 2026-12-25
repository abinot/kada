<div dir="rtl" class="p-2 sm:p-4 md:p-6 space-y-4 md:space-y-6">
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <flux:heading size="xl">یادآور رکورد</flux:heading>
            <flux:subheading>برای «{{ $record->title ?: 'رکورد بدون عنوان' }}» در «{{ $project->name }}»</flux:subheading>
        </div>
        <flux:button
            :href="route('projects.records.show', ['current_team' => $team, 'project' => $project, 'record' => $record])"
            variant="outline"
            icon="arrow-right"
            size="sm"
            wire:navigate
        >
            بازگشت به رکورد
        </flux:button>
    </div>

    @if ($accessError !== '')
        <flux:card class="border-red-200">
            <flux:text class="text-red-600">{{ $accessError }}</flux:text>
        </flux:card>
    @else
        <flux:card class="space-y-4">
            @if (! empty($reminder['status']))
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="flex flex-wrap items-center gap-2">
                        <flux:badge size="sm" color="{{ ($reminder['status'] ?? '') === 'done' ? 'green' : 'amber' }}">
                            {{ ($reminder['status'] ?? '') === 'done' ? 'انجام‌شده' : 'در انتظار' }}
                        </flux:badge>
                        @if (! empty($reminder['due_at']))
                            <flux:text class="text-sm text-neutral-500">
                                سررسید:
                                {{ $reminder['due_at'] instanceof \DateTimeInterface
                                    ? $reminder['due_at']->format('Y-m-d H:i')
                                    : $reminder['due_at'] }}
                                <bdi>{{ $reminder['timezone'] }}</bdi>
                            </flux:text>
                        @endif
                    </div>
                    <div class="flex flex-wrap gap-2">
                        @unless (($reminder['status'] ?? '') === 'done')
                            <flux:button size="xs" wire:click="snooze(15)">۱۵ دقیقه تعویق</flux:button>
                            <flux:button size="xs" wire:click="snooze(60)">یک ساعت تعویق</flux:button>
                            <flux:button size="xs" variant="outline" icon="check" wire:click="complete">
                                {{ $reminder['recurrence'] === 'none' ? 'انجام شد' : 'انجام شد و پایان تکرار' }}
                            </flux:button>
                        @endunless
                        <flux:button size="xs" variant="outline" class="text-red-600" icon="trash" wire:click="clear">
                            حذف یادآور
                        </flux:button>
                    </div>
                </div>
                @error('minutes') <flux:text class="text-sm text-red-600">{{ $message }}</flux:text> @enderror
                @if ($reminder['history'])
                    <details wire:key="reminder-history" class="rounded-lg bg-zinc-50 p-3 text-sm dark:bg-zinc-800">
                        <summary class="cursor-pointer font-medium">تاریخچهٔ یادآور</summary>
                        <ol class="mt-3 flex flex-col gap-2">
                            @foreach ($reminder['history'] as $entry)
                                <li wire:key="history-{{ $loop->index }}" class="flex flex-wrap justify-between gap-2">
                                    <span>{{ $entry['event'] }}</span>
                                    <time dir="ltr" class="text-xs text-zinc-500 dark:text-zinc-400" datetime="{{ $entry['at'] }}">{{ \Plugins\Reminder\ReminderSchedule::local($entry['at'], $reminder['timezone'])->format('Y-m-d H:i') }}</time>
                                </li>
                            @endforeach
                        </ol>
                    </details>
                @endif
            @endif

            @if ($formError !== '')
                <div class="rounded-lg border border-red-200 bg-red-50 dark:bg-red-900/10 p-3">
                    <flux:text class="text-sm text-red-600">{{ $formError }}</flux:text>
                </div>
            @endif

            <form wire:submit="save" class="space-y-4">
                @include('partials.reminder-fields')

                <div class="flex justify-end gap-2">
                    <flux:button
                        type="button"
                        variant="ghost"
                        :href="route('projects.records.show', ['current_team' => $team, 'project' => $project, 'record' => $record])"
                        wire:navigate
                    >
                        انصراف
                    </flux:button>
                    <flux:button type="submit" variant="primary">ذخیره یادآور</flux:button>
                </div>
            </form>
        </flux:card>
    @endif
</div>
