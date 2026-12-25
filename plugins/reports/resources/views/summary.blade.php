<section class="space-y-3" dir="rtl">
    <div class="flex items-center justify-between gap-2">
        <flux:heading size="lg">گزارش‌های میزکار</flux:heading>
        <flux:button size="sm" :href="route('reports.dashboard', ['current_team' => $team])" wire:navigate>گزارش‌ساز</flux:button>
    </div>
    <div class="grid gap-4 lg:grid-cols-3">
        @forelse ($charts as $chart)
            @include('kada-reports::chart', ['chart' => $chart])
        @empty
            <flux:text>گزارشی ذخیره نشده است.</flux:text>
        @endforelse
    </div>
</section>
