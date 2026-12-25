<div class="p-3 sm:p-5 md:p-6">
    <div class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div class="min-w-0">
            <flux:heading size="xl">مدیریت افزونه‌ها</flux:heading>
            <flux:subheading>افزونه‌های نصب‌شده و وضعیت فعال‌سازی آن‌ها در تیم «{{ $team?->name }}»</flux:subheading>
        </div>
        <div class="flex flex-wrap gap-2">
            <flux:button variant="outline" size="sm" icon="arrow-path" wire:click="refreshPlugins">
                بروزرسانی فهرست
            </flux:button>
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
    </div>

    @if ($error !== '')
        <div class="rounded-lg border border-red-200 bg-red-50 dark:bg-red-900/10 p-3">
            <flux:text class="text-sm text-red-600">{{ $error }}</flux:text>
        </div>
    @endif

    <div class="space-y-4">
        @forelse ($plugins as $plugin)
            <flux:card class="space-y-4" wire:key="plugin-{{ $plugin['slug'] }}">
                <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-3">
                    <div class="space-y-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <flux:heading size="sm">{{ $plugin['name'] }}</flux:heading>
                            <flux:badge size="sm" color="zinc">
                                {{ $plugin['type_label'] }}
                            </flux:badge>
                            @if ($plugin['official'])
                                <flux:badge size="sm" color="green">رسمی</flux:badge>
                            @endif
                            @if ($plugin['mandatory'] || $plugin['is_module'])
                                <flux:badge size="sm" color="amber">الزامی</flux:badge>
                            @endif
                            <flux:badge size="sm" color="zinc">{{ $plugin['slug'] }}</flux:badge>
                            <flux:badge size="sm" color="zinc">نسخه {{ $plugin['version'] }}</flux:badge>
                            @if ($plugin['global_fallback'])
                                <flux:badge size="sm" color="amber">فعال از کل سامانه</flux:badge>
                            @elseif ($plugin['team_active'])
                                <flux:badge size="sm" color="green">فعال در این تیم</flux:badge>
                            @else
                                <flux:badge size="sm" color="zinc">غیرفعال در این تیم</flux:badge>
                            @endif
                        </div>
                        <flux:text class="text-sm text-neutral-500">
                            {{ $plugin['description'] ?: 'بدون توضیح' }}
                        </flux:text>
                        @if ($plugin['requires'] !== [])
                            <flux:text class="text-xs text-neutral-400">
                                نیازمند: {{ implode('، ', $plugin['requires']) }}
                            </flux:text>
                        @endif
                    </div>

                    <div class="shrink-0 flex flex-wrap gap-2">
                        @if ($plugin['is_module'])
                            <flux:badge size="sm" color="zinc">قابل غیرفعال‌سازی نیست</flux:badge>
                        @elseif (! $plugin['supports_team'])
                            <flux:badge size="sm" color="zinc">فقط محدوده سراسری</flux:badge>
                        @else
                            <flux:button
                                size="sm"
                                variant="{{ $plugin['team_active'] ? 'danger' : 'primary' }}"
                                wire:click="toggleActivation('{{ $plugin['slug'] }}')"
                            >
                                {{ $plugin['team_active'] ? 'غیرفعال‌سازی برای تیم' : 'فعال‌سازی برای تیم' }}
                            </flux:button>
                        @endif
                        @if ($plugin['has_settings'])
                            <flux:button
                                type="button"
                                size="sm"
                                variant="outline"
                                icon="adjustments-horizontal"
                                wire:click="openSettings('{{ $plugin['slug'] }}')"
                            >
                                تنظیمات پیشرفته
                            </flux:button>
                        @endif
                    </div>
                </div>

                @if (! $plugin['is_module'] && $plugin['permissions'] !== [])
                    <div class="border-t border-zinc-200 dark:border-zinc-700 pt-3 space-y-2">
                        <flux:text class="text-xs text-neutral-500">دسترسی‌ها (مجوزهای این تیم):</flux:text>
                        <div class="flex flex-wrap gap-1.5">
                            @foreach ($plugin['permissions'] as $permission)
                                <flux:button
                                    type="button"
                                    size="xs"
                                    variant="{{ $permission['granted'] ? 'primary' : 'outline' }}"
                                    aria-pressed="{{ $permission['granted'] ? 'true' : 'false' }}"
                                    wire:click="togglePermission('{{ $plugin['slug'] }}', '{{ $permission['name'] }}')"
                                >
                                    {{ $permission['label'] }}
                                    ({{ $permission['granted'] ? 'دارد' : 'ندارد' }})
                                </flux:button>
                            @endforeach
                        </div>
                    </div>

                    @if ($editingSettingsSlug === $plugin['slug'])
                        <div class="border-t border-zinc-200 dark:border-zinc-700 pt-3 space-y-3" data-test="plugin-advanced-settings">
                            <flux:heading size="sm">تنظیمات پیشرفته {{ $plugin['name'] }}</flux:heading>
                            <flux:text class="text-xs text-neutral-500">
                                تنظیمات این افزونه برای تیم به‌صورت JSON ذخیره می‌شود.
                            </flux:text>
                            @if ($settingsError !== '')
                                <flux:text class="text-sm text-red-600" role="alert">{{ $settingsError }}</flux:text>
                            @endif
                            <label class="sr-only" for="plugin-settings-json-{{ $plugin['slug'] }}">JSON تنظیمات {{ $plugin['name'] }}</label>
                            <textarea
                                id="plugin-settings-json-{{ $plugin['slug'] }}"
                                wire:model="settingsJson"
                                rows="6"
                                dir="ltr"
                                spellcheck="false"
                                class="w-full rounded-lg border border-zinc-300 bg-white p-2 font-mono text-sm text-zinc-800 dark:border-zinc-600 dark:bg-zinc-900 dark:text-zinc-100"
                            ></textarea>
                            <div class="flex gap-2 justify-end">
                                <flux:button type="button" size="sm" variant="ghost" wire:click="closeSettings">انصراف</flux:button>
                                <flux:button type="button" size="sm" variant="primary" wire:click="saveSettings">ذخیره تنظیمات</flux:button>
                            </div>
                        </div>
                    @endif
                @endif
            </flux:card>
        @empty
            <flux:card class="text-center py-8">
                <flux:text>هنوز افزونه‌ای ثبت نشده است.</flux:text>
            </flux:card>
        @endforelse
    </div>
</div>
