<div class="p-2 sm:p-4 md:p-6 space-y-4 md:space-y-6">
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <flux:heading size="xl">چهارچوب‌ها</flux:heading>
            <flux:subheading>نمونه‌های آماده برای ثبت سریع‌تر و معتبرتر رکوردها در «{{ $team?->name }}»</flux:subheading>
        </div>
        <flux:button
            :href="route('khoneh', ['current_team' => $team])"
            variant="outline"
            icon="arrow-right"
            size="sm"
            wire:navigate
        >
            بازگشت
        </flux:button>
    </div>

    @if ($accessError !== '')
        <flux:card class="border-red-200">
            <flux:text class="text-red-600">{{ $accessError }}</flux:text>
        </flux:card>
    @else
        <flux:card class="space-y-4">
            <div class="flex items-center justify-between gap-2">
                <flux:heading size="lg">
                    {{ $editingId ? 'ویرایش چهارچوب' : 'ساخت چهارچوب جدید' }}
                </flux:heading>

                @if ($editingId)
                    <flux:button type="button" size="sm" variant="ghost" wire:click="resetForm">
                        ساخت جدید
                    </flux:button>
                @endif
            </div>

            @if ($formError !== '')
                <div class="rounded-lg border border-red-200 bg-red-50 dark:bg-red-900/10 p-3">
                    <flux:text class="text-sm text-red-600">{{ $formError }}</flux:text>
                </div>
            @endif

            <form wire:submit="save" class="space-y-4">
                <div class="grid grid-cols-12 gap-3">
                    <div class="col-span-12 sm:col-span-5">
                        <flux:input wire:model="name" label="نام چهارچوب" placeholder="نمونه کارمندان" required />
                    </div>
                    <div class="col-span-12 sm:col-span-5">
                        <flux:input wire:model="description" label="توضیحات (اختیاری)" placeholder="مثلاً: مدیریت کارهای تیم" />
                    </div>
                    <div class="col-span-12 sm:col-span-2">
                        <flux:select wire:model="mode" label="حالت">
                            <flux:select.option value="loose">آزاد</flux:select.option>
                            <flux:select.option value="strict">سخت‌گیرانه</flux:select.option>
                        </flux:select>
                    </div>
                </div>

                <flux:text class="text-sm text-neutral-500">
                    در حالت آزاد، فیلدهای اضافه هم پذیرفته می‌شوند. در حالت سخت‌گیرانه فقط فیلدهای تعریف‌شده قبول می‌شوند.
                </flux:text>

                <div class="space-y-3">
                    <flux:heading size="sm">فیلدها</flux:heading>

                    @foreach ($fields as $i => $field)
                        <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 p-3 space-y-3" wire:key="field-{{ $i }}">
                            <div class="grid grid-cols-12 gap-2 items-end">
                                <div class="col-span-6 sm:col-span-3">
                                    <flux:input wire:model="fields.{{ $i }}.key" label="کلید" placeholder="name" />
                                </div>
                                <div class="col-span-6 sm:col-span-3">
                                    <flux:input wire:model="fields.{{ $i }}.label" label="برچسب" placeholder="نام" />
                                </div>
                                <div class="col-span-5 sm:col-span-2">
                                    <flux:select wire:model="fields.{{ $i }}.type" label="نوع">
                                        <flux:select.option value="string">متن کوتاه</flux:select.option>
                                        <flux:select.option value="text">متن بلند</flux:select.option>
                                        <flux:select.option value="integer">عدد صحیح</flux:select.option>
                                        <flux:select.option value="decimal">عدد اعشاری</flux:select.option>
                                        <flux:select.option value="boolean">بله/خیر</flux:select.option>
                                        <flux:select.option value="date">تاریخ</flux:select.option>
                                        <flux:select.option value="datetime">تاریخ و زمان</flux:select.option>
                                        <flux:select.option value="json">JSON</flux:select.option>
                                    </flux:select>
                                </div>
                                <div class="col-span-4 sm:col-span-2">
                                    <flux:switch wire:model="fields.{{ $i }}.required" label="الزامی" />
                                </div>
                                <div class="col-span-3 sm:col-span-2 flex justify-end">
                                    <flux:button
                                        type="button"
                                        variant="ghost"
                                        icon="trash"
                                        class="text-red-600"
                                        wire:click="removeField({{ $i }})"
                                    />
                                </div>
                            </div>

                            <div class="grid grid-cols-12 gap-2">
                                <div class="col-span-12 sm:col-span-4">
                                    <flux:input wire:model="fields.{{ $i }}.pattern" label="الگوی اعتبارسنجی (Regex)" placeholder="^77\d{8}$" />
                                </div>
                                <div class="col-span-12 sm:col-span-4">
                                    <flux:input wire:model="fields.{{ $i }}.allowed" label="مقادیر مجاز (با ویرگول جدا کن)" placeholder="new، done" />
                                </div>
                                <div class="col-span-6 sm:col-span-2">
                                    <flux:input wire:model="fields.{{ $i }}.min" label="حداقل" />
                                </div>
                                <div class="col-span-6 sm:col-span-2">
                                    <flux:input wire:model="fields.{{ $i }}.max" label="حداکثر" />
                                </div>
                                <div class="col-span-6 sm:col-span-2">
                                    <flux:input wire:model="fields.{{ $i }}.min_length" label="حداقل طول" />
                                </div>
                                <div class="col-span-6 sm:col-span-2">
                                    <flux:input wire:model="fields.{{ $i }}.max_length" label="حداکثر طول" />
                                </div>
                            </div>
                        </div>
                    @endforeach

                    <flux:button type="button" variant="outline" icon="plus" wire:click="addField">
                        افزودن فیلد
                    </flux:button>
                </div>

                @php $dueFieldOptions = $this->reminderDueFieldOptions(); @endphp
                <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 p-3 space-y-3">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <flux:heading size="sm">یادآور خودکار پیش‌فرض</flux:heading>
                            <flux:text class="text-xs text-neutral-500">
                                اگر فعال باشد، هنگام ثبت با این چهارچوب برای فیلد سررسید، یادآور دوره‌ای ساخته می‌شود.
                            </flux:text>
                        </div>
                        <flux:switch wire:model.live="reminderEnabled" label="یادآور خودکار" />
                    </div>

                    @if ($reminderEnabled)
                        @if ($dueFieldOptions === [])
                            <flux:text class="text-sm text-amber-600">
                                برای یادآور خودکار، اول یک فیلد از نوع تاریخ یا تاریخ و زمان بساز.
                            </flux:text>
                        @else
                            <div class="grid grid-cols-12 gap-3">
                                <div class="col-span-12 sm:col-span-6">
                                    <flux:select wire:model="reminderDueField" label="فیلد سررسید">
                                        <flux:select.option value="">انتخاب فیلد سررسید</flux:select.option>
                                        @foreach ($dueFieldOptions as $fieldKey => $fieldLabel)
                                            <flux:select.option value="{{ $fieldKey }}">{{ $fieldLabel }}</flux:select.option>
                                        @endforeach
                                    </flux:select>
                                </div>
                                <div class="col-span-6 sm:col-span-3">
                                    <flux:input wire:model="reminderDaysBefore" type="number" min="0" max="365" label="شروع چند روز قبل؟" />
                                </div>
                                <div class="col-span-6 sm:col-span-3">
                                    <flux:input wire:model="reminderIntervalDays" type="number" min="1" max="365" label="هر چند روز یک‌بار؟" />
                                </div>
                                <div class="col-span-12 sm:col-span-8">
                                    <flux:input wire:model="reminderMessage" label="متن یادآور (اختیاری)" placeholder="یادآوری سررسید" />
                                </div>
                                <div class="col-span-12 sm:col-span-4 flex items-end">
                                    <flux:switch wire:model="reminderShowMe" label="نمایش به من در داشبورد" />
                                </div>
                            </div>
                        @endif
                    @endif
                </div>

                <div class="flex justify-end gap-2">
                    <flux:button type="button" variant="ghost" wire:click="resetForm">پاک کردن فرم</flux:button>
                    <flux:button type="submit" variant="primary">
                        {{ $editingId ? 'ذخیره تغییرات' : 'ساخت چهارچوب' }}
                    </flux:button>
                </div>
            </form>
        </flux:card>

        <flux:card class="space-y-4">
            <flux:heading size="lg">چهارچوب‌های این تیم</flux:heading>

            @if ($templates === [])
                <div class="text-center py-8">
                    <flux:text>هنوز چهارچوبی ساخته نشده است.</flux:text>
                </div>
            @else
                <div class="space-y-3">
                    @foreach ($templates as $template)
                        <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 p-3" wire:key="template-{{ $template['id'] }}">
                            <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-3">
                                <div class="space-y-1">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <flux:heading size="sm">{{ $template['name'] }}</flux:heading>
                                        <flux:badge size="sm" color="{{ ($template['mode'] ?? 'loose') === 'strict' ? 'amber' : 'zinc' }}">
                                            {{ ($template['mode'] ?? 'loose') === 'strict' ? 'سخت‌گیرانه' : 'آزاد' }}
                                        </flux:badge>
                                        @unless ($this->isManagedTemplate($template))
                                            <flux:badge size="sm" color="zinc">سراسری</flux:badge>
                                        @endunless
                                        @if (($template['reminder']['enabled'] ?? false))
                                            <flux:badge size="sm" color="amber">
                                                یادآور خودکار
                                                ({{ $template['reminder']['days_before'] ?? 7 }} روز قبل، هر {{ $template['reminder']['interval_days'] ?? 1 }} روز)
                                            </flux:badge>
                                        @endif
                                    </div>
                                    <flux:text class="text-sm text-neutral-500">
                                        {{ $template['description'] ?: 'بدون توضیح' }}
                                    </flux:text>
                                    <div class="flex flex-wrap gap-1.5 pt-1">
                                        @foreach ($template['fields'] as $field)
                                            <flux:badge size="sm" color="zinc">
                                                {{ $field['label'] }} ({{ $field['type'] }})
                                                @if ($field['required']) * @endif
                                            </flux:badge>
                                        @endforeach
                                    </div>
                                </div>

                                @if ($this->isManagedTemplate($template))
                                    <div class="flex gap-2">
                                        <flux:button size="xs" variant="outline" icon="pencil" wire:click="edit({{ $template['id'] }})">
                                            ویرایش
                                        </flux:button>
                                        <flux:button
                                            size="xs"
                                            variant="outline"
                                            icon="trash"
                                            class="text-red-600"
                                            wire:click="confirmDelete({{ $template['id'] }})"
                                        >
                                            حذف
                                        </flux:button>
                                    </div>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </flux:card>
    @endif

    <flux:modal name="delete-template-modal" wire:model="showDeleteModal" class="max-w-sm">
        <div class="space-y-4">
            <flux:heading size="lg">حذف چهارچوب</flux:heading>
            <flux:text>این چهارچوب حذف شود؟ رکوردهایی که قبلاً با آن ساخته شده‌اند حذف نمی‌شوند.</flux:text>
            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="filled">انصراف</flux:button>
                </flux:modal.close>
                <flux:button variant="danger" wire:click="deleteTemplate">بله، حذف کن</flux:button>
            </div>
        </div>
    </flux:modal>
</div>
