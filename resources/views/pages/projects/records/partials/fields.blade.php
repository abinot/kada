<flux:card class="space-y-4">
    <flux:input wire:model="title" label="عنوان (اختیاری)" placeholder="مثلاً: رضا بهرامیان" />
    <flux:textarea wire:model="note" label="یادداشت (اختیاری)" rows="2" />
</flux:card>

<flux:card class="space-y-4">
    <flux:heading size="sm">مقادیر</flux:heading>
    @if (in_array('relation', array_column($rows, 'type'), true))
        <flux:input wire:model.live.debounce.350ms="relationSearch" label="جستجوی رکورد مرتبط در همین پروژه" placeholder="عنوان یا شماره رکورد" />
    @endif
    @foreach ($rows as $i => $row)
        @php $type = $row['type'] ?? 'string'; @endphp
        <div class="grid grid-cols-12 items-start gap-2" wire:key="row-{{ $row['id'] ?? 'new' }}-{{ $i }}">
            <div class="col-span-12 sm:col-span-4">
                @if (! empty($row['parent_id']))
                    <code dir="ltr" class="block break-all text-xs text-zinc-500">{{ $row['path'] }}{{ $row['key'] }}</code>
                @else
                    <flux:input wire:model="rows.{{ $i }}.key" placeholder="کلید، مثل name" aria-label="کلید {{ $i + 1 }}" />
                @endif
                <flux:error name="rows.{{ $i }}.key" />
            </div>
            <div class="col-span-5 sm:col-span-3">
                <flux:select wire:model.live="rows.{{ $i }}.type" aria-label="نوع {{ $i + 1 }}">
                    @foreach (\App\Services\RecordFields::TYPES as $key => $label)
                        <flux:select.option wire:key="type-{{ $i }}-{{ $key }}" value="{{ $key }}">{{ $label }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:error name="rows.{{ $i }}.type" />
            </div>
            <div class="col-span-6 space-y-1 sm:col-span-4" wire:key="input-{{ $i }}-{{ $type }}">
                @if ($type === 'boolean')
                    <flux:switch wire:model="rows.{{ $i }}.value" aria-label="مقدار {{ $i + 1 }}" />
                @elseif (in_array($type, ['text', 'json'], true))
                    <flux:textarea wire:model="rows.{{ $i }}.value" rows="2" aria-label="مقدار {{ $i + 1 }}" />
                @elseif ($type === 'attachment')
                    <input wire:model="uploads.{{ $i }}" type="file" accept=".pdf,.jpg,.jpeg,.png,.webp,.txt,.csv" class="block w-full text-sm" aria-label="پیوست {{ $i + 1 }}" />
                    <flux:text class="text-xs">تصویر، PDF، متن یا CSV تا ۱۰ مگابایت</flux:text>
                    @if (isset($row['id']) && is_string($row['value'] ?? null))
                        <flux:text class="break-all text-xs">فایل فعلی: {{ $row['value'] }}</flux:text>
                    @endif
                    <flux:error name="uploads.{{ $i }}" />
                    <span wire:loading wire:target="uploads.{{ $i }}" class="text-xs">در حال بارگذاری…</span>
                @elseif ($type === 'relation')
                    <flux:select wire:model="rows.{{ $i }}.value" aria-label="رکورد مرتبط {{ $i + 1 }}">
                        <flux:select.option value="">انتخاب رکورد…</flux:select.option>
                        @foreach ($this->relationOptions as $option)
                            <flux:select.option wire:key="link-{{ $i }}-{{ $option->id }}" value="{{ $option->id }}">#{{ $option->id }} {{ $option->title }}</flux:select.option>
                        @endforeach
                    </flux:select>
                @elseif ($type === 'formula')
                    <flux:input wire:model="rows.{{ $i }}.value" dir="ltr" placeholder="{price} * {count}" aria-label="فرمول {{ $i + 1 }}" />
                    <flux:text class="text-xs">چهار عمل اصلی و پرانتز با کلیدهای عددی یکتا؛ مثل <bdi dir="ltr">{price} * {count}</bdi></flux:text>
                @elseif (in_array($type, ['integer', 'decimal'], true))
                    <flux:input wire:model="rows.{{ $i }}.value" type="number" step="{{ $type === 'decimal' ? '0.000001' : '1' }}" dir="ltr" aria-label="عدد {{ $i + 1 }}" />
                @elseif (in_array($type, ['date', 'datetime'], true))
                    <flux:input wire:model="rows.{{ $i }}.value" type="{{ $type === 'date' ? 'date' : 'datetime-local' }}" step="1" dir="ltr" aria-label="تاریخ {{ $i + 1 }}" />
                @else
                    <flux:input wire:model="rows.{{ $i }}.value" aria-label="مقدار {{ $i + 1 }}" />
                @endif
                <flux:error name="rows.{{ $i }}.value" />
            </div>
            <div class="col-span-1">
                <flux:button type="button" variant="ghost" icon="x-mark" wire:click="removeRow({{ $i }})" class="text-red-600" aria-label="حذف فیلد {{ $i + 1 }}" />
            </div>
        </div>
    @endforeach
    <flux:button type="button" variant="outline" icon="plus" wire:click="addRow">افزودن مقدار</flux:button>
</flux:card>
