<details class="rounded-xl border border-zinc-200 p-3 dark:border-zinc-700">
    <summary class="cursor-pointer text-sm font-medium">نماهای ذخیره‌شده ({{ $this->savedViews->count() }})</summary>
    <div class="mt-3 space-y-3">
        <div class="flex flex-wrap gap-2">
            @foreach ($this->savedViews as $view)
                <div wire:key="view-{{ $view->id }}" class="flex items-center gap-1 rounded-lg bg-zinc-100 px-2 dark:bg-zinc-800">
                    <flux:button variant="ghost" size="sm" wire:click="applyView({{ $view->id }})">{{ $view->name }} · {{ $view->shared ? 'تیمی' : 'شخصی' }}</flux:button>
                    @if ($view->user_id === auth()->id())
                        <flux:button variant="ghost" size="sm" icon="x-mark" wire:click="deleteView({{ $view->id }})" wire:confirm="این نما حذف شود؟" aria-label="حذف نما" />
                    @endif
                </div>
            @endforeach
        </div>
        <form wire:submit="saveView" class="flex flex-wrap items-center gap-3">
            <flux:input wire:model="viewName" placeholder="نام نما" aria-label="نام نما" class="min-w-36 flex-1" />
            @can('update', $project)
                <flux:checkbox wire:model="shareView" label="اشتراک با تیم" />
            @endcan
            <flux:button type="submit" variant="primary" size="sm">ذخیره نما</flux:button>
        </form>
        <flux:error name="viewName" />
        <flux:text class="text-xs">جستجو، فیلترها، ترتیب و ستون‌های فعلی ذخیره می‌شوند. با همان نام می‌توانی نمای خودت را به‌روزرسانی کنی.</flux:text>
    </div>
</details>
