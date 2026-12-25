<flux:card class="space-y-3" data-test="framework-summary">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <flux:heading>چهارچوب: {{ $template['name'] }}</flux:heading>
        @if ($status !== null)
            <flux:badge color="blue">وضعیت رکورد: {{ $status }}</flux:badge>
        @endif
    </div>
    @if ($deadlines !== [])
        <flux:heading size="sm">سررسیدهای تکمیلی</flux:heading>
        @foreach ($deadlines as $key => $deadline)
            <div class="flex flex-wrap items-center justify-between gap-2 text-sm" wire:key="deadline-{{ $key }}">
                <span>{{ $deadline['label'] }} · <bdi dir="ltr">{{ $deadline['due_at'] }}</bdi></span>
                <flux:text class="text-xs">
                    @if ($deadline['next_at'])
                        اعلان بعدی: <bdi dir="ltr">{{ $deadline['next_at'] }}</bdi>
                    @else
                        اعلان‌ها ارسال شدند
                    @endif
                </flux:text>
            </div>
        @endforeach
    @endif
</flux:card>
