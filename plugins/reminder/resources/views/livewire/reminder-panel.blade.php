<div class="p-2 sm:p-4 md:p-6 space-y-4 md:space-y-6">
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
                            </flux:text>
                        @endif
                    </div>
                    <div class="flex gap-2">
                        @unless (($reminder['status'] ?? '') === 'done')
                            <flux:button size="xs" variant="outline" icon="check" wire:click="complete">
                                انجام شد
                            </flux:button>
                        @endunless
                        <flux:button size="xs" variant="outline" class="text-red-600" icon="trash" wire:click="clear">
                            حذف یادآور
                        </flux:button>
                    </div>
                </div>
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
