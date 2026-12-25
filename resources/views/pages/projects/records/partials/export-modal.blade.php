<flux:modal name="export-modal" class="max-w-lg">
    <div class="space-y-4">
        <div>
            <flux:heading size="lg">خروجی گرفتن</flux:heading>
            <flux:subheading>
                {{ $this->records->total() }} رکورد.
                @if (!empty($selectedExportColumns))
                    فقط ستون‌های انتخاب‌شده: {{ count($selectedExportColumns) }} ستون.
                @else
                    همه‌ی ستون‌های جدول.
                @endif
            </flux:subheading>
        </div>

        @if (!empty($selectedExportColumns))
            <div class="p-3 bg-zinc-100 dark:bg-zinc-800 rounded-md">
                <div class="text-xs text-zinc-700 dark:text-zinc-300 mb-1">ستون‌های انتخابی:</div>
                <div class="flex flex-wrap gap-1">
                    @foreach ($selectedExportColumns as $col)
                        <code class="text-xs px-1.5 py-0.5 bg-white dark:bg-zinc-900 rounded">{{ $col }}</code>
                    @endforeach
                </div>
            </div>
        @endif

        <div class="space-y-2 rounded-lg bg-zinc-50 p-3 dark:bg-zinc-800">
            <flux:heading size="sm">خروجی در پس‌زمینه</flux:heading>
            <flux:text class="text-xs">برای پروژه‌های بزرگ، همهٔ رکوردها را در صف پردازش کن. اگر ستونی برای خروجی انتخاب نکرده‌ای، تمام ستون‌ها ذخیره می‌شوند. پیوست‌ها با نام فایل صادر می‌شوند.</flux:text>
            <div class="flex flex-wrap gap-2">
                <flux:button size="sm" wire:click="queueExport('ndjson')">صف NDJSON</flux:button>
                <flux:button size="sm" wire:click="queueExport('json')">صف JSON</flux:button>
                @if (! empty($selectedRecords))
                    <flux:button size="sm" wire:click="queueExport('ndjson', true)">فقط رکوردهای انتخابی</flux:button>
                @endif
            </div>
        </div>

        <div class="space-y-2">
            {{-- JSON --}}
            <button
                type="button"
                wire:click="exportProject('json')"
                class="w-full flex items-center gap-3 p-3 rounded-md border border-zinc-200 dark:border-zinc-700 hover:bg-zinc-50 dark:hover:bg-zinc-800 text-start"
            >
                <flux:icon name="code-bracket" class="size-5 text-zinc-600" />
                <div class="flex-1">
                    <div class="font-medium">JSON</div>
                    <div class="text-xs text-neutral-500">آرایه‌ی آبجکت‌ها، خوانا برای انسان</div>
                </div>
            </button>

            {{-- NDJSON --}}
            <button
                type="button"
                wire:click="exportProject('ndjson')"
                class="w-full flex items-center gap-3 p-3 rounded-md border border-zinc-200 dark:border-zinc-700 hover:bg-zinc-50 dark:hover:bg-zinc-800 text-start"
            >
                <flux:icon name="queue-list" class="size-5 text-zinc-600 dark:text-zinc-400" />
                <div class="flex-1">
                    <div class="font-medium">NDJSON</div>
                    <div class="text-xs text-neutral-500">هر خط یک رکورد — مناسب import های بزرگ</div>
                </div>
            </button>

            {{-- SQLite --}}
            <button
                type="button"
                wire:click="exportProject('sqlite')"
                class="w-full flex items-center gap-3 p-3 rounded-md border border-zinc-200 dark:border-zinc-700 hover:bg-zinc-50 dark:hover:bg-zinc-800 text-start"
            >
                <flux:icon name="circle-stack" class="size-5 text-zinc-600 dark:text-zinc-400" />
                <div class="flex-1">
                    <div class="font-medium">SQLite</div>
                    <div class="text-xs text-neutral-500">دیتابیس مستقل — قابل بازکردن هرجا</div>
                </div>
            </button>

            {{-- CSV --}}
            <button
                type="button"
                wire:click="exportProject('csv')"
                class="w-full flex items-center gap-3 p-3 rounded-md border border-zinc-200 dark:border-zinc-700 hover:bg-zinc-50 dark:hover:bg-zinc-800 text-start"
            >
                <flux:icon name="table-cells" class="size-5 text-zinc-600 dark:text-zinc-400" />
                <div class="flex-1">
                    <div class="font-medium">CSV</div>
                    <div class="text-xs text-neutral-500">صفحه‌گسترده — سازگار با Excel و Google Sheets</div>
                </div>
            </button>

            {{-- XLSX --}}
            <button
                type="button"
                wire:click="exportProject('xlsx')"
                class="w-full flex items-center gap-3 p-3 rounded-md border border-zinc-200 dark:border-zinc-700 hover:bg-zinc-50 dark:hover:bg-zinc-800 text-start"
            >
                <flux:icon name="table-cells" class="size-5 text-zinc-600 dark:text-zinc-400" />
                <div class="flex-1">
                    <div class="font-medium">Excel (XLSX)</div>
                    <div class="text-xs text-neutral-500">فایل اکسل واقعی با سرستون‌های خوانا</div>
                </div>
            </button>

            {{-- ZIP --}}
            <button
                type="button"
                wire:click="exportProject('zip')"
                class="w-full flex items-center gap-3 p-3 rounded-md border border-zinc-200 dark:border-zinc-700 hover:bg-zinc-50 dark:hover:bg-zinc-800 text-start"
            >
                <flux:icon name="arrow-down-tray" class="size-5 text-zinc-600 dark:text-zinc-400" />
                <div class="flex-1">
                    <div class="font-medium">ZIP چندفرمتی</div>
                    <div class="text-xs text-neutral-500">JSON + NDJSON + CSV + Excel در یک فایل فشرده</div>
                </div>
            </button>
        </div>

        <div class="pt-3 border-t border-zinc-200 dark:border-zinc-700 space-y-3">
            <div>
                <flux:heading size="sm">بسته ZIP سفارشی</flux:heading>
                <flux:text class="text-xs text-neutral-500 mt-1">فرمت‌های دلخواه را انتخاب کن و همه را یک‌جا دریافت کن.</flux:text>
            </div>
            <div class="grid grid-cols-2 gap-2">
                <flux:checkbox wire:model.live="exportFormats" value="json" label="JSON" />
                <flux:checkbox wire:model.live="exportFormats" value="ndjson" label="NDJSON" />
                <flux:checkbox wire:model.live="exportFormats" value="sqlite" label="SQLite" />
                <flux:checkbox wire:model.live="exportFormats" value="csv" label="CSV" />
                <flux:checkbox wire:model.live="exportFormats" value="xlsx" label="Excel (XLSX)" />
            </div>
            <flux:button type="button" variant="primary" icon="arrow-down-tray" wire:click="exportProjectBundle">
                دریافت بسته ZIP
            </flux:button>
        </div>

        <div class="pt-3 border-t border-zinc-200 dark:border-zinc-700">
            <flux:heading size="sm" class="mb-2">خروجی کل میزکار (تیم)</flux:heading>
            <flux:text class="text-xs text-neutral-500 mb-3">
                پروژه‌ها و رکوردهای قابل مشاهدهٔ تیم {{ $team->name }} در یک فایل.
            </flux:text>
            <div class="grid grid-cols-2 sm:grid-cols-5 gap-2">
                <flux:button size="sm" variant="outline" wire:click="exportWorkspace('json')">
                    JSON
                </flux:button>
                <flux:button size="sm" variant="outline" wire:click="exportWorkspace('ndjson')">
                    NDJSON
                </flux:button>
                <flux:button size="sm" variant="outline" wire:click="exportWorkspace('sqlite')">
                    SQLite
                </flux:button>
                <flux:button size="sm" variant="outline" wire:click="exportWorkspace('xlsx')">
                    Excel
                </flux:button>
                <flux:button size="sm" variant="outline" wire:click="exportWorkspace('zip')">
                    ZIP
                </flux:button>
            </div>
            <flux:text class="text-[11px] text-neutral-400 mt-2">
                خروجی CSV برای کل میزکار پشتیبانی نمی‌شود.
            </flux:text>
        </div>

        <div class="flex justify-end">
            <flux:modal.close>
                <flux:button variant="filled">بستن</flux:button>
            </flux:modal.close>
        </div>
    </div>
</flux:modal>
