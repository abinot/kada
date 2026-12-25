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
        @if ($canManage)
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

                <section class="space-y-3 rounded-lg border border-zinc-200 p-3 dark:border-zinc-700">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <flux:heading size="sm">گردش کار رکورد</flux:heading>
                        <flux:button type="button" size="sm" variant="outline" icon="plus" wire:click="addStatus">افزودن وضعیت</flux:button>
                    </div>
                    <flux:text class="text-sm">برای هر وضعیت، مقصدهای مجاز را مشخص کنید. اگر مقصدی انتخاب نکنید، وضعیت نهایی است.</flux:text>
                    @foreach ($statuses as $index => $state)
                        <div class="flex flex-col gap-3 sm:flex-row sm:items-center" wire:key="workflow-row-{{ $index }}">
                            <flux:input wire:model.live.blur="statuses.{{ $index }}" label="نام وضعیت" maxlength="80" placeholder="مثلاً در حال بررسی" />
                            <div class="flex-1">
                                <flux:checkbox.group wire:model="transitions.{{ $index }}" label="تغییر مجاز به">
                                    <div class="flex flex-wrap gap-3">
                                        @foreach ($statuses as $targetIndex => $target)
                                            @if ($targetIndex !== $index && filled($target))
                                                <flux:checkbox wire:key="to-{{ $index }}-{{ $targetIndex }}" :value="$target" :label="$target" />
                                            @endif
                                        @endforeach
                                    </div>
                                </flux:checkbox.group>
                            </div>
                            <flux:button type="button" size="sm" variant="ghost" icon="trash" wire:click="removeStatus({{ $index }})">حذف وضعیت</flux:button>
                        </div>
                    @endforeach
                    @if ($statuses !== [])
                        <flux:select wire:model="initialStatus" label="وضعیت آغازین">
                            <flux:select.option value="">اولین وضعیت</flux:select.option>
                            @foreach ($statuses as $index => $state)
                                @if (filled($state))
                                    <flux:select.option wire:key="initial-{{ $index }}" :value="$state">{{ $state }}</flux:select.option>
                                @endif
                            @endforeach
                        </flux:select>
                    @endif
                </section>

                <div class="space-y-3">
                    <flux:heading size="sm">فیلدها</flux:heading>

                    @foreach ($fields as $i => $field)
                        <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 p-3 space-y-3" wire:key="field-{{ $i }}">
                            <div class="grid grid-cols-12 gap-2 items-end">
                                <div class="col-span-6 sm:col-span-3">
                                    <flux:input wire:model.live.blur="fields.{{ $i }}.key" label="کلید" placeholder="name" dir="ltr" />
                                </div>
                                <div class="col-span-6 sm:col-span-3">
                                    <flux:input wire:model.live.blur="fields.{{ $i }}.label" label="برچسب" placeholder="نام" />
                                </div>
                                <div class="col-span-5 sm:col-span-2">
                                    <flux:select wire:model.live="fields.{{ $i }}.type" label="نوع">
                                        @foreach ($fieldLabels as $type => $typeLabel)
                                            <flux:select.option wire:key="type-{{ $i }}-{{ $type }}" :value="$type">{{ $typeLabel }}</flux:select.option>
                                        @endforeach
                                    </flux:select>
                                </div>
                                <div class="col-span-4 sm:col-span-2">
                                    <flux:switch wire:model.live="fields.{{ $i }}.required" label="الزامی" />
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

                            @php $fieldType = $field['type'] ?? 'string'; @endphp
                            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                <flux:input wire:model="fields.{{ $i }}.pattern" label="الگوی اعتبارسنجی (Regex)" dir="ltr" maxlength="500" placeholder="^77\d{8}$" />
                                <flux:input wire:model="fields.{{ $i }}.allowed" label="مقادیر مجاز (با ویرگول جدا کن)" placeholder="عادی، فوری" />
                                @if (in_array($fieldType, ['string', 'text'], true))
                                    <flux:input wire:model="fields.{{ $i }}.min_length" type="number" min="0" label="حداقل طول" />
                                    <flux:input wire:model="fields.{{ $i }}.max_length" type="number" min="0" label="حداکثر طول" />
                                @elseif (in_array($fieldType, ['integer', 'decimal', 'date', 'datetime'], true))
                                    @php $boundType = match ($fieldType) { 'date' => 'date', 'datetime' => 'datetime-local', default => 'number' }; @endphp
                                    <flux:input wire:model="fields.{{ $i }}.min" :type="$boundType" step="any" label="حداقل" />
                                    <flux:input wire:model="fields.{{ $i }}.max" :type="$boundType" step="any" label="حداکثر" />
                                @endif
                            </div>

                            @foreach (['visible_if' => 'نمایش مشروط', 'required_if' => 'الزام مشروط'] as $rule => $caption)
                                @continue($rule === 'required_if' && ($field['required'] ?? false))
                                @php
                                    $source = $field[$rule]['field'] ?? '';
                                    $conditionModel = "fields.{$i}.{$rule}";
                                    $sourceType = array_column($fields, 'type', 'key')[$source] ?? null;
                                @endphp
                                <div class="grid gap-3 sm:grid-cols-3" wire:key="condition-{{ $i }}-{{ $rule }}">
                                    <flux:select wire:model.live="{{ $conditionModel }}.field" :label="$caption">
                                        <flux:select.option value="">بدون شرط</flux:select.option>
                                        @if ($statuses !== [])
                                            <flux:select.option value="__status">وضعیت رکورد</flux:select.option>
                                        @endif
                                        @foreach ($fields as $otherIndex => $other)
                                            @if ($otherIndex !== $i && filled($other['key'] ?? ''))
                                                <flux:select.option wire:key="source-{{ $i }}-{{ $rule }}-{{ $otherIndex }}" :value="$other['key']">{{ ($other['label'] ?? '') ?: $other['key'] }}</flux:select.option>
                                            @endif
                                        @endforeach
                                    </flux:select>
                                    @if ($source !== '')
                                        <flux:select wire:model.live="{{ $conditionModel }}.operator" label="شرط">
                                            @foreach (\Plugins\Framework\FrameworkWorkflow::OPERATORS as $operator => $operatorName)
                                                <flux:select.option wire:key="operator-{{ $i }}-{{ $rule }}-{{ $operator }}" :value="$operator">{{ $operatorName }}</flux:select.option>
                                            @endforeach
                                        </flux:select>
                                        @if (in_array($field[$rule]['operator'] ?? 'equals', ['equals', 'not_equals'], true))
                                            @if ($source === '__status' || $sourceType === 'boolean')
                                                <flux:select wire:model="{{ $conditionModel }}.value" label="مقدار شرط">
                                                    <flux:select.option value="">انتخاب کنید</flux:select.option>
                                                    @if ($sourceType === 'boolean')
                                                        <flux:select.option value="1">بله</flux:select.option>
                                                        <flux:select.option value="0">خیر</flux:select.option>
                                                    @else
                                                        @foreach ($statuses as $index => $state)
                                                            <flux:select.option wire:key="condition-status-{{ $i }}-{{ $rule }}-{{ $index }}" :value="$state">{{ $state }}</flux:select.option>
                                                        @endforeach
                                                    @endif
                                                </flux:select>
                                            @else
                                                <flux:input wire:model="{{ $conditionModel }}.value" label="مقدار شرط" />
                                            @endif
                                        @endif
                                    @endif
                                </div>
                            @endforeach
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
                                یادآور اصلی در داشبورد و سررسیدهای تکمیلی در اعلان‌های سازندهٔ رکورد نمایش داده می‌شوند.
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
                                            <flux:select.option wire:key="primary-{{ $fieldKey }}" value="{{ $fieldKey }}">{{ $fieldLabel }}</flux:select.option>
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
                            @if ($statuses !== [])
                                <flux:checkbox.group wire:model="reminderStatuses" label="فقط در این وضعیت‌ها (خالی یعنی همه)">
                                    <div class="flex flex-wrap gap-3">
                                        @foreach ($statuses as $index => $state)
                                            <flux:checkbox wire:key="primary-status-{{ $index }}" :value="$state" :label="$state" />
                                        @endforeach
                                    </div>
                                </flux:checkbox.group>
                            @endif

                            @foreach ($additionalReminders as $i => $extra)
                                <div class="space-y-3 border-t border-zinc-200 pt-3 dark:border-zinc-700" wire:key="extra-{{ $i }}">
                                    <div class="flex items-center justify-between gap-2">
                                        <flux:heading size="sm">سررسید تکمیلی {{ $i + 1 }}</flux:heading>
                                        <flux:button type="button" size="sm" variant="ghost" icon="trash" wire:click="removeReminder({{ $i }})">حذف سررسید</flux:button>
                                    </div>
                                    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                        <flux:select wire:model="additionalReminders.{{ $i }}.due_field" label="فیلد سررسید">
                                            <flux:select.option value="">انتخاب فیلد سررسید</flux:select.option>
                                            @foreach ($dueFieldOptions as $fieldKey => $fieldLabel)
                                                <flux:select.option wire:key="extra-option-{{ $i }}-{{ $fieldKey }}" :value="$fieldKey">{{ $fieldLabel }}</flux:select.option>
                                            @endforeach
                                        </flux:select>
                                        <flux:input wire:model="additionalReminders.{{ $i }}.days_before" type="number" min="0" max="365" label="شروع چند روز قبل؟" />
                                        <flux:input wire:model="additionalReminders.{{ $i }}.interval_days" type="number" min="1" max="365" label="هر چند روز یک‌بار؟" />
                                        <flux:input wire:model="additionalReminders.{{ $i }}.message" label="متن یادآور (اختیاری)" />
                                    </div>
                                    @if ($statuses !== [])
                                        <flux:checkbox.group wire:model="additionalReminders.{{ $i }}.statuses" label="فقط در این وضعیت‌ها (خالی یعنی همه)">
                                            <div class="flex flex-wrap gap-3">
                                                @foreach ($statuses as $index => $state)
                                                    <flux:checkbox wire:key="extra-status-{{ $i }}-{{ $index }}" :value="$state" :label="$state" />
                                                @endforeach
                                            </div>
                                        </flux:checkbox.group>
                                    @endif
                                </div>
                            @endforeach
                            @if (count($additionalReminders) + 1 < count($dueFieldOptions))
                                <flux:button type="button" variant="outline" size="sm" icon="plus" wire:click="addReminder">افزودن سررسید</flux:button>
                            @endif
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
        @endif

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
                                                {{ count($template['reminders']) }} یادآور خودکار
                                            </flux:badge>
                                        @endif
                                        @if ($template['workflow']['statuses'] !== [])
                                            <flux:badge size="sm" color="blue">گردش کار: {{ implode('، ', $template['workflow']['statuses']) }}</flux:badge>
                                        @endif
                                    </div>
                                    <flux:text class="text-sm text-neutral-500">
                                        {{ $template['description'] ?: 'بدون توضیح' }}
                                    </flux:text>
                                    <div class="flex flex-wrap gap-1.5 pt-1">
                                        @foreach ($template['fields'] as $field)
                                            <flux:badge size="sm" color="zinc" wire:key="badge-{{ $template['id'] }}-{{ $field['key'] }}">
                                                {{ $field['label'] }} ({{ $fieldLabels[$field['type']] }})
                                                @if ($field['required']) * @endif
                                            </flux:badge>
                                        @endforeach
                                    </div>
                                </div>

                                @if ($canManage && $this->isManagedTemplate($template))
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
