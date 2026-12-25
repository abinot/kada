@php
    if ($this->defaultReminderInterval === null) {
        return;
    }

    $reminderUsers = $this->reminderRecipients();
    $previewDates = $this->reminderPreviewDates();
    $previewTotal = $this->reminderPreviewTotal();
    $remainingPreview = max(0, $previewTotal - count($previewDates));
    $hasMorePreview = $remainingPreview > 0;
    $recipientsSelected = count($this->recipientIds) > 0;
@endphp

<div dir="rtl" class="space-y-4 rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900 p-3 sm:p-4">
    <div class="flex flex-wrap items-center gap-2">
        <flux:icon name="bell" class="size-4 text-zinc-500" />
        <flux:heading size="sm">تنظیمات یادآور</flux:heading>
        @if (! empty($reminder['status']))
            <flux:badge size="sm" color="{{ ($reminder['status'] ?? '') === 'done' ? 'green' : 'amber' }}">
                {{ ($reminder['status'] ?? '') === 'done' ? 'انجام‌شده' : 'در انتظار' }}
            </flux:badge>
        @endif
    </div>

    <flux:textarea
        wire:model="message"
        label="متن یادآور"
        rows="3"
        placeholder="مثلاً: تماس با مشتری"
    />
    @error('message')
        <flux:text class="text-sm text-red-600">{{ $message }}</flux:text>
    @enderror

    <flux:input
        wire:model.live="dueAt"
        type="datetime-local"
        label="زمان سررسید"
    />
    @error('dueAt')
        <flux:text class="text-sm text-red-600">{{ $message }}</flux:text>
    @enderror

    <div class="grid gap-3 sm:grid-cols-2">
        <flux:select label="منطقهٔ زمانی سررسید" wire:model="reminderTimezone" dir="ltr">
            @foreach (DateTimeZone::listIdentifiers() as $zone)
                <option wire:key="reminder-zone-{{ $zone }}" value="{{ $zone }}">{{ $zone }}</option>
            @endforeach
        </flux:select>
        <flux:select label="تکرار یادآور" wire:model="recurrence">
            @foreach (\Plugins\Reminder\ReminderSchedule::FREQUENCIES as $frequency => $label)
                <option wire:key="reminder-frequency-{{ $frequency }}" value="{{ $frequency }}">{{ $label }}</option>
            @endforeach
        </flux:select>
    </div>
    <flux:text class="text-xs text-zinc-500">اعلان‌ها برای گیرندگان مجاز فرستاده می‌شوند. روش دریافت را در <a class="underline" href="{{ route('notifications.index') }}" wire:navigate>مرکز اعلان‌ها</a> تنظیم کنید.</flux:text>

    <div class="grid gap-3 sm:grid-cols-2">
        <label class="flex items-start gap-2 rounded-lg border border-zinc-200 dark:border-zinc-700 p-3 cursor-pointer {{ $recipientsSelected ? 'opacity-60' : '' }}">
            <input
                type="checkbox"
                wire:model.live="showMe"
                @disabled($recipientsSelected || $showAll)
                class="mt-0.5 size-4 rounded border-zinc-300"
            />
            <span class="text-sm">
                <span class="block font-medium">نمایش به من در داشبورد</span>
                <span class="block text-xs text-zinc-500">یادآور در داشبورد خودم دیده شود.</span>
            </span>
        </label>

        <label class="flex items-start gap-2 rounded-lg border border-zinc-200 dark:border-zinc-700 p-3 cursor-pointer">
            <input type="checkbox" wire:model.live="showAll" class="mt-0.5 size-4 rounded border-zinc-300" />
            <span class="text-sm">
                <span class="block font-medium">نمایش به همه کاربران میزکار در داشبورد</span>
                <span class="block text-xs text-zinc-500">با فعال‌کردن این گزینه، نمایش به من هم فعال می‌شود.</span>
            </span>
        </label>
    </div>

    @if ($reminderUsers->isNotEmpty())
        <div class="space-y-2" wire:key="reminder-recipients-box">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <flux:text class="text-sm font-medium">یادآوری برای کاربران انتخابی</flux:text>
                <flux:text class="text-xs text-zinc-500">
                    {{ $recipientsSelected ? 'با انتخاب کاربر، «نمایش به من» غیرفعال می‌شود.' : 'می‌توانی چند کاربر را انتخاب کنی.' }}
                </flux:text>
            </div>
            <div class="grid gap-2 sm:grid-cols-2 max-h-48 overflow-y-auto rounded-lg border border-zinc-200 dark:border-zinc-700 p-2">
                @foreach ($reminderUsers as $teamUser)
                    <label wire:key="recipient-{{ $teamUser->id }}" class="flex items-center gap-2 rounded-md px-2 py-1.5 text-sm hover:bg-zinc-50 dark:hover:bg-zinc-800 cursor-pointer">
                        <input
                            type="checkbox"
                            value="{{ $teamUser->id }}"
                            wire:model.live="recipientIds"
                            class="size-4 rounded border-zinc-300"
                        />
                        <span class="truncate">{{ $teamUser->name }}</span>
                        @if ((int) $teamUser->id === (int) auth()->id())
                            <span class="text-xs text-zinc-400">(خودم)</span>
                        @endif
                    </label>
                @endforeach
            </div>
            @error('recipientIds')
                <flux:text class="text-sm text-red-600">{{ $message }}</flux:text>
            @enderror
        </div>
    @endif

    <div class="rounded-lg border border-dashed border-zinc-300 dark:border-zinc-700 p-3 space-y-3">
        <label class="flex items-start gap-2 cursor-pointer">
            <input type="checkbox" wire:model.live="preNotifyEnabled" class="mt-0.5 size-4 rounded border-zinc-300" />
            <span class="text-sm">
                <span class="block font-medium">یادآوری دوره‌ای پیش از سررسید</span>
                <span class="block text-xs text-zinc-500">در بازهٔ انتخابی، در ساعت سررسید به وقت محلی اعلان می‌فرستیم. روز سررسید فقط یک اعلان دارد.</span>
            </span>
        </label>

        @if ($preNotifyEnabled)
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <div>
                    <label class="mb-1 block text-xs text-zinc-500" for="pre-notify-start">از تاریخ</label>
                    <input
                        id="pre-notify-start"
                        type="date"
                        wire:model.live="preNotifyStart"
                        class="w-full rounded-lg border border-zinc-300 dark:border-zinc-700 bg-white dark:bg-zinc-900 px-3 py-2 text-sm"
                    />
                    @error('preNotifyStart')
                        <flux:text class="mt-1 text-xs text-red-600">{{ $message }}</flux:text>
                    @enderror
                </div>
                <div>
                    <label class="mb-1 block text-xs text-zinc-500" for="pre-notify-end">تا تاریخ</label>
                    <input
                        id="pre-notify-end"
                        type="date"
                        wire:model.live="preNotifyEnd"
                        class="w-full rounded-lg border border-zinc-300 dark:border-zinc-700 bg-white dark:bg-zinc-900 px-3 py-2 text-sm"
                    />
                    @error('preNotifyEnd')
                        <flux:text class="mt-1 text-xs text-red-600">{{ $message }}</flux:text>
                    @enderror
                </div>
                <div>
                    <label class="mb-1 block text-xs text-zinc-500" for="pre-notify-interval">هر چند روز یک‌بار؟</label>
                    <input
                        id="pre-notify-interval"
                        type="number"
                        min="1"
                        max="365"
                        wire:model.live="preNotifyInterval"
                        class="w-full rounded-lg border border-zinc-300 dark:border-zinc-700 bg-white dark:bg-zinc-900 px-3 py-2 text-sm"
                    />
                    @error('preNotifyInterval')
                        <flux:text class="mt-1 text-xs text-red-600">{{ $message }}</flux:text>
                    @enderror
                </div>
            </div>

            @if ($previewDates !== [])
                <div class="rounded-lg bg-zinc-50 dark:bg-zinc-800/60 p-2.5 space-y-2">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <flux:text class="text-xs font-medium">
                            تاریخ‌های یادآوری ({{ number_format($previewTotal) }} تاریخ)
                        </flux:text>
                        <flux:text class="text-xs text-zinc-500">
                            پیش‌نمایش {{ count($previewDates) }} از {{ number_format($previewTotal) }}
                        </flux:text>
                    </div>
                    <div class="flex flex-wrap gap-1.5" data-test="reminder-preview-dates">
                        @foreach ($previewDates as $date)
                            <flux:badge wire:key="preview-{{ $date }}" size="sm" color="zinc">{{ $date }}</flux:badge>
                        @endforeach
                    </div>
                    @if ($hasMorePreview)
                        <div class="flex flex-wrap items-center gap-2 pt-1" data-test="reminder-load-more-box">
                            <flux:button
                                type="button"
                                size="xs"
                                variant="outline"
                                wire:click="loadMorePreview(15)"
                            >
                                بارگذاری ادامه ۱۵ تاریخ دیگر
                            </flux:button>
                            <flux:text class="text-xs text-zinc-500">
                                {{ number_format($remainingPreview) }} تاریخ دیگر باقی مانده است.
                            </flux:text>
                        </div>
                    @endif
                </div>
            @elseif ($preNotifyStart !== '' && $preNotifyEnd !== '')
                <flux:text class="text-xs text-zinc-500">بازه تاریخ معتبری برای نمایش وجود ندارد.</flux:text>
            @endif
        @endif
    </div>

    @if (! empty($reminder['due_at']))
        <flux:text class="text-xs text-zinc-500">
            آخرین سررسید ثبت‌شده:
            {{ $reminder['due_at'] instanceof \DateTimeInterface
                ? $reminder['due_at']->format('Y-m-d H:i')
                : $reminder['due_at'] }}
        </flux:text>
    @endif
</div>
