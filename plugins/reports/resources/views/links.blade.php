<div class="flex flex-wrap items-center gap-2">
    <flux:heading>گزارش‌های میزکارها</flux:heading>
    @foreach ($teams as $workspace)
        <flux:button size="sm" :href="route('reports.dashboard', ['current_team' => $workspace])" wire:navigate>{{ $workspace->name }}</flux:button>
    @endforeach
</div>
