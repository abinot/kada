<flux:modal name="column-picker" class="max-w-2xl">
    <div class="space-y-4">
        <div>
            <flux:heading size="lg">انتخاب ستون‌های نمایش</flux:heading>
            <flux:subheading>
                {{ count($availableColumns) }} ستون از {{ count($availableKeys) }} کلید یکتا در این پروژه. {{ count($this->selectedColumnDefinitions) }} ستون انتخاب شده.
            </flux:subheading>
        </div>

        <div class="flex flex-wrap gap-2">
            <flux:input
                wire:model.live.debounce.300ms="columnSearch"
                placeholder="جستجوی کلید یا شناسه..."
                icon="magnifying-glass"
                class="min-w-44 flex-1"
            />
            <flux:button size="sm" wire:click="selectTopColumns(10)" variant="outline">
                ۱۰ پرتکرار
            </flux:button>
            <flux:button size="sm" wire:click="selectTopColumns(20)" variant="outline">
                ۲۰ پرتکرار
            </flux:button>
            <flux:button size="sm" wire:click="clearColumns" variant="ghost" class="text-red-600">
                پاک کردن
            </flux:button>
        </div>

        <div class="max-h-96 space-y-1 overflow-y-auto rounded-md border border-zinc-200 p-2 dark:border-zinc-700">
            @forelse ($this->filteredAvailableColumns as $column)
                @php $selected = in_array($column['id'], $selectedColumns); @endphp
                <label class="flex cursor-pointer items-center gap-2 rounded p-2 hover:bg-zinc-50 dark:hover:bg-zinc-800" wire:key="picker-{{ $column['id'] }}">
                    <input
                        type="checkbox"
                        wire:click="toggleColumn('{{ $column['id'] }}')"
                        @checked($selected)
                        class="rounded border-zinc-300 dark:border-zinc-600"
                        aria-label="نمایش ستون {{ $column['key'] }} ({{ $column['short'] }})"
                    />
                    <span class="flex min-w-0 flex-1 flex-col">
                        <code class="truncate text-xs">{{ $column['key'] }}</code>
                        <span dir="ltr" class="font-mono text-[10px] text-neutral-400">{{ $column['short'] }}</span>
                    </span>
                    <span class="shrink-0 text-xs text-neutral-400">{{ $column['count'] }} بار</span>
                </label>
            @empty
                <flux:text class="py-4 text-center text-neutral-500">ستونی یافت نشد.</flux:text>
            @endforelse
        </div>

        <div class="flex justify-end">
            <flux:modal.close>
                <flux:button variant="filled">بستن</flux:button>
            </flux:modal.close>
        </div>
    </div>
</flux:modal>
