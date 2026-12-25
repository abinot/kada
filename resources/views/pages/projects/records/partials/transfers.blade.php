@if ($this->exports->isNotEmpty())
    <flux:card class="space-y-2 p-3">
        <flux:heading size="sm">خروجی‌های من</flux:heading>
        <flux:text class="text-xs">فایل‌ها تا ۲۴ ساعت پس از آماده شدن فقط برای تو قابل دانلود هستند.</flux:text>
        @if ($this->exports->whereIn('status', ['pending', 'processing'])->isNotEmpty())
            <div wire:poll.8s></div>
        @endif
        @foreach ($this->exports as $batch)
            <div class="flex flex-wrap items-center gap-3 text-sm" wire:key="export-{{ $batch->id }}">
                <bdi>{{ strtoupper($batch->format) }}</bdi>
                <time dir="ltr">{{ $batch->created_at->format('Y-m-d H:i') }}</time>
                @if ($batch->isDownloadable())
                    <a class="font-medium text-blue-700 underline dark:text-blue-300" href="{{ route('projects.records.export.download', ['current_team' => $team, 'project' => $project, 'batch' => $batch]) }}" download>دانلود {{ number_format($batch->record_count) }} رکورد</a>
                @else
                    <span>{{ match ($batch->status) { 'pending' => 'در صف', 'processing' => 'در حال پردازش', 'failed' => $batch->error_message, default => 'منقضی شده' } }}</span>
                @endif
            </div>
        @endforeach
    </flux:card>
@endif
