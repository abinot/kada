<fieldset class="space-y-4 rounded-xl border border-zinc-200 p-3 dark:border-zinc-700">
    <legend class="px-2 text-sm font-medium">دسترسی پروژه‌ها</legend>
    @if ($this->accessPresets->isNotEmpty())
        <details class="text-sm">
            <summary class="cursor-pointer">کپی دسترسی از نقش‌های این میزکار</summary>
            <p class="mt-2 text-xs leading-6">یک نقش را انتخاب کن، سپس دسترسی‌ها را برای این عضو تنظیم کن. تغییرات بعدی دو عضو مستقل است.</p>
            <div class="mt-2 flex flex-wrap gap-2">
                @foreach ($this->accessPresets as $id => $title)
                    <flux:button type="button" size="sm" wire:key="preset-{{ $id }}" wire:click="copyAccess({{ $id }})">{{ $title }}</flux:button>
                @endforeach
            </div>
        </details>
    @endif
    <flux:input label="عنوان نقش دلخواه (اختیاری)" wire:model="accessLabel" placeholder="مثلاً حسابدار" maxlength="60" />
    <flux:checkbox wire:model="canCreateProjects" label="ساخت پروژه جدید" :disabled="! in_array('view', $defaultAccess, true)" />
    <flux:separator />
    <flux:text>مجوز پیش‌فرض برای پروژه‌های فعلی و آینده است. برای دسترسی فقط به چند پروژه، «مشاهده» را بردار و پروژه‌های مجاز را جدا انتخاب کن.</flux:text>
    <div class="grid grid-cols-2 gap-3">
        @foreach (\App\Services\ProjectAccess::ABILITIES as $ability => $label)
            <flux:checkbox wire:key="default-{{ $ability }}" wire:model.live="defaultAccess" :value="$ability" :label="$label" :disabled="$ability !== 'view' && ! in_array('view', $defaultAccess, true)" />
        @endforeach
    </div>
    <flux:error name="projectAccess" />
    @foreach ($projects as $item)
        @php $custom = array_key_exists($item->id, $projectAccess); @endphp
        <div wire:key="access-{{ $item->id }}" class="space-y-3 border-t border-zinc-200 pt-3 dark:border-zinc-700">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="text-sm font-medium">{{ $item->name }}</div>
                <flux:button size="xs" type="button" wire:click="customizeAccess({{ $item->id }})">{{ $custom ? 'بازگشت به پیش‌فرض' : 'تنظیم جداگانه' }}</flux:button>
            </div>
            @if ($custom)
                <div class="grid grid-cols-2 gap-3">
                    @foreach (\App\Services\ProjectAccess::ABILITIES as $ability => $label)
                        <flux:checkbox wire:key="right-{{ $item->id }}-{{ $ability }}" wire:model.live="projectAccess.{{ $item->id }}" :value="$ability" :label="$label" :disabled="$ability !== 'view' && ! in_array('view', $projectAccess[$item->id], true)" />
                    @endforeach
                </div>
            @endif
        </div>
    @endforeach
</fieldset>
