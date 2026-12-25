<flux:modal name="duplicate-rows-warning" wire:model="showDuplicateModal" class="max-w-md">
    <div class="space-y-4">
        <flux:heading size="lg">کلید تکراری داری</flux:heading>
        @if (! empty($duplicateWarnings['duplicate_keys']))
            <div class="rounded-md bg-amber-50 p-3 text-sm text-amber-800 dark:bg-amber-900/20 dark:text-amber-200">
                چند فیلد با کلید تکراری داری: {{ implode('، ', $duplicateWarnings['duplicate_keys']) }}
            </div>
        @endif
        @if (! empty($duplicateWarnings['exact_duplicates']))
            <div class="rounded-md bg-red-50 p-3 text-sm text-red-800 dark:bg-red-900/20 dark:text-red-200">
                دو یا چند فیلد با کلید و مقدار کاملاً یکسان داری: {{ implode('، ', $duplicateWarnings['exact_duplicates']) }}
            </div>
        @endif
        <div class="flex flex-wrap justify-end gap-2">
            <flux:button type="button" variant="ghost" wire:click="$set('showDuplicateModal', false)">برگردم و ویرایش کنم</flux:button>
            @if (! empty($duplicateWarnings['exact_duplicates']))
                <flux:button type="button" variant="outline" wire:click="confirmDuplicateSave('keep_one')">فقط یکی را نگه دار</flux:button>
            @endif
            <flux:button type="button" variant="primary" wire:click="confirmDuplicateSave('keep_both')">ادامه و ذخیره همه</flux:button>
        </div>
    </div>
</flux:modal>
