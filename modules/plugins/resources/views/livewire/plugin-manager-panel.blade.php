<div class="p-3 sm:p-5 md:p-6">
    <div class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div class="min-w-0">
            <flux:heading size="xl">مدیریت افزونه‌ها</flux:heading>
            <flux:subheading>تنظیمات و مجوزهای میزکار «{{ $team->name }}»</flux:subheading>
            <flux:text class="mt-1 text-xs">نصب و ارتقا از پوشهٔ محلی مورد اعتماد سرور برای همهٔ میزکارها انجام می‌شود. غیرفعال‌سازی داده‌ها را نگه می‌دارد.</flux:text>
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
            <flux:card id="plugin-{{ $plugin['slug'] }}" class="space-y-4" wire:key="plugin-{{ $plugin['slug'] }}">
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
                            @if (! $plugin['installed'])
                                <flux:badge size="sm" color="blue">آمادهٔ نصب</flux:badge>
                            @elseif ($plugin['is_module'])
                                <flux:badge size="sm" color="green">فعال در سامانه</flux:badge>
                            @elseif ($plugin['global_fallback'])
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
                        @if ($plugin['update'])
                            <flux:button size="sm" wire:click="installLocal('{{ $plugin['slug'] }}', true)" wire:confirm="نسخه و داده‌های افزونه برای همهٔ میزکارها به‌روزرسانی شود؟">
                                ارتقا به {{ $plugin['update'] }}
                            </flux:button>
                        @endif
                        @if (! $plugin['installed'])
                            <flux:button size="sm" variant="primary" wire:click="installLocal('{{ $plugin['slug'] }}')">نصب بستهٔ محلی</flux:button>
                        @elseif ($plugin['is_module'])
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
                                {{ $plugin['schema'] ? 'تنظیمات' : 'تنظیمات پیشرفته' }}
                            </flux:button>
                        @endif
                        @if ($plugin['slug'] === 'reports' && $plugin['team_active'] && \Illuminate\Support\Facades\Route::has('reports.dashboard'))
                            <flux:button size="sm" :href="route('reports.dashboard', ['current_team' => $team])" wire:navigate>گزارش‌ساز</flux:button>
                        @endif
                    </div>
                </div>

                @if ($plugin['installed'] && ! $plugin['is_module'] && $plugin['permissions'] !== [])
                    <div class="border-t border-zinc-200 dark:border-zinc-700 pt-3 space-y-2">
                        <flux:text class="text-xs text-neutral-500">دسترسی‌ها (مجوزهای این تیم):</flux:text>
                        <div class="flex flex-wrap gap-1.5">
                            @foreach ($plugin['permissions'] as $permission)
                                <flux:button
                                    type="button"
                                    wire:key="permission-{{ $plugin['slug'] }}-{{ $permission['name'] }}"
                                    :disabled="! $plugin['team_active']"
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
                @endif

                @if ($editingSettingsSlug === $plugin['slug'])
                    <form wire:submit="saveSettings" class="space-y-4 border-t border-zinc-200 pt-4 dark:border-zinc-700" data-test="plugin-advanced-settings">
                        <flux:heading size="sm">تنظیمات {{ $plugin['name'] }}</flux:heading>
                        @if ($settingsError !== '')
                            <flux:text class="text-sm text-red-600" role="alert">{{ $settingsError }}</flux:text>
                        @endif
                        @if ($plugin['schema'] !== [])
                            <div class="grid gap-4 md:grid-cols-2">
                                @foreach ($plugin['schema'] as $key => $field)
                                    @continue($field['hidden'] ?? false)
                                    @if (($field['type'] ?? '') === 'list')
                                        <div class="col-span-full space-y-3" wire:key="list-{{ $key }}">
                                            <flux:heading>{{ $field['label'] ?? $key }}</flux:heading>
                                            <flux:text>{{ $field['help'] ?? '' }}</flux:text>
                                            @foreach (is_array($settings[$key] ?? null) ? $settings[$key] : [] as $i => $row)
                                                <fieldset class="grid gap-3 rounded-xl border border-zinc-200 p-4 sm:grid-cols-2 lg:grid-cols-3 dark:border-zinc-700" wire:key="row-{{ $key }}-{{ $i }}">
                                                    <legend class="px-2 text-sm">{{ $field['label'] ?? $key }} · {{ $i + 1 }}</legend>
                                                    @foreach ($field['fields'] as $name => $item)
                                                        @include('plugins-manager::settings-field', ['definition' => $item, 'model' => "settings.$key.$i.$name"])
                                                    @endforeach
                                                    <div class="col-span-full flex justify-end">
                                                        <flux:button type="button" size="sm" variant="danger" wire:click="removeRow('{{ $key }}', {{ $i }})">حذف</flux:button>
                                                    </div>
                                                </fieldset>
                                            @endforeach
                                            <flux:button type="button" size="sm" wire:click="addRow('{{ $key }}')">افزودن {{ $field['label'] ?? $key }}</flux:button>
                                        </div>
                                    @else
                                        @include('plugins-manager::settings-field', ['definition' => $field, 'model' => "settings.$key"])
                                    @endif
                                @endforeach
                            </div>
                        @endif
                        @if ($plugin['schema'] === [] || $plugin['legacy_settings'])
                            <details @if ($plugin['schema'] === [] || $errors->has('settingsJson')) open @endif>
                                <summary class="mb-2 cursor-pointer text-sm">تنظیمات پیشرفته</summary>
                                <flux:textarea label="گزینه‌های تکمیلی (JSON)" wire:model="settingsJson" rows="6" dir="ltr" spellcheck="false" />
                            </details>
                        @endif
                        <div class="flex justify-end gap-2">
                            <flux:button type="button" size="sm" variant="ghost" wire:click="closeSettings">انصراف</flux:button>
                            <flux:button type="submit" size="sm" variant="primary">ذخیره تنظیمات</flux:button>
                        </div>
                    </form>
                @endif
            </flux:card>
        @empty
            <flux:card class="text-center py-8">
                <flux:text>هنوز افزونه‌ای ثبت نشده است.</flux:text>
            </flux:card>
        @endforelse
    </div>
</div>
