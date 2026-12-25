@props([
    'invitation',
    'action',
])

<div data-test="team-invitation-alert">
    <div class="flex gap-3 rounded-lg border border-zinc-200 bg-zinc-50 px-4 py-3 text-sm text-zinc-900 dark:border-zinc-700 dark:bg-zinc-900/60 dark:text-zinc-100">
        <flux:icon name="information-circle" class="mt-0.5 size-4 shrink-0 text-zinc-600 dark:text-zinc-400" />

        <div>
            دعوت به تیم «{{ $invitation['teamName'] }}» — برای ادامه، «{{ $action }}» را کامل کن.
        </div>
    </div>
</div>
