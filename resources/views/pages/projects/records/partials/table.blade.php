@php
    $columns = $this->selectedColumnDefinitions;
@endphp

<flux:card class="overflow-hidden p-0 w-full max-w-none">
    <div class="w-full max-w-none overflow-x-auto" dir="rtl">
        <table class="w-full min-w-[760px] table-auto text-start text-sm" data-test="records-table">
            <thead class="border-b border-zinc-200 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900">
                <tr>
                    <th class="w-10 px-3 py-2 text-start">
                        <input
                            type="checkbox"
                            wire:model.live="selectAll"
                            class="rounded border-zinc-300 dark:border-zinc-600"
                            aria-label="انتخاب همه"
                        />
                    </th>

                    <th class="px-3 py-2 text-start text-xs font-medium text-neutral-500">
                        <button type="button" wire:click="sort('id')" class="flex items-center gap-1 hover:text-neutral-900 dark:hover:text-neutral-100">
                            #
                            @if ($sortBy === 'id')
                                <flux:icon :name="$sortDir === 'asc' ? 'chevron-up' : 'chevron-down'" class="size-3" />
                            @endif
                        </button>
                    </th>

                    <th class="min-w-[140px] px-3 py-2 text-start text-xs font-medium text-neutral-500">
                        <button type="button" wire:click="sort('title')" class="flex items-center gap-1 hover:text-neutral-900 dark:hover:text-neutral-100">
                            عنوان
                            @if ($sortBy === 'title')
                                <flux:icon :name="$sortDir === 'asc' ? 'chevron-up' : 'chevron-down'" class="size-3" />
                            @endif
                        </button>
                    </th>

                    @foreach ($columns as $column)
                        <th class="min-w-[120px] px-3 py-2 text-start align-top" wire:key="column-header-{{ $column['id'] }}">
                            <div class="flex items-start gap-1.5">
                                <input
                                    type="checkbox"
                                    wire:click="toggleColumnSelection('{{ $column['id'] }}')"
                                    @checked(in_array($column['id'], $selectedExportColumns))
                                    class="mt-1 rounded border-zinc-300 dark:border-zinc-600"
                                    title="برای خروجی انتخاب کن"
                                    aria-label="انتخاب ستون {{ $column['key'] }} برای خروجی"
                                />
                                <button
                                    type="button"
                                    wire:click="sort('{{ $column['id'] }}')"
                                    class="flex min-w-0 flex-col items-start gap-0.5 text-start hover:text-neutral-900 dark:hover:text-neutral-100"
                                    title="مرتب‌سازی بر اساس این مقدار"
                                >
                                    <span class="flex items-center gap-1 text-xs font-medium">
                                        <span class="truncate">{{ $column['key'] }}</span>
                                        @if ($sortBy === $column['id'])
                                            <flux:icon :name="$sortDir === 'asc' ? 'chevron-up' : 'chevron-down'" class="size-3 shrink-0" />
                                        @endif
                                    </span>
                                    <span dir="ltr" class="font-mono text-[10px] font-normal text-neutral-400">
                                        {{ $column['short'] }}
                                    </span>
                                </button>
                            </div>
                        </th>
                    @endforeach

                    <x-plugin-hook name="records.table.header" :context="['project' => $project, 'team' => $team, 'records' => $this->records->getCollection()]" />
                    <th class="whitespace-nowrap px-3 py-2 text-start text-xs font-medium text-neutral-500">
                        <button type="button" wire:click="sort('created_at')" class="flex items-center gap-1 hover:text-neutral-900 dark:hover:text-neutral-100">
                            ایجاد
                            @if ($sortBy === 'created_at')
                                <flux:icon :name="$sortDir === 'asc' ? 'chevron-up' : 'chevron-down'" class="size-3" />
                            @endif
                        </button>
                    </th>

                    <th class="whitespace-nowrap px-3 py-2 text-start text-xs font-medium text-neutral-500">
                        <button type="button" wire:click="sort('updated_at')" class="flex items-center gap-1 hover:text-neutral-900 dark:hover:text-neutral-100">
                            به‌روزرسانی
                            @if ($sortBy === 'updated_at')
                                <flux:icon :name="$sortDir === 'asc' ? 'chevron-up' : 'chevron-down'" class="size-3" />
                            @endif
                        </button>
                    </th>

                    <th class="w-24 px-3 py-2"></th>
                </tr>
            </thead>

            <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                @foreach ($this->records as $record)
                    @php
                        $isSelected = in_array((string) $record->id, $selectedRecords);
                        $rights = $this->recordRights[$record->id] ?? ['edit' => false, 'delete' => false];
                        $rootsByKey = $record->rootValues->groupBy('key');
                    @endphp

                    <tr wire:key="record-row-{{ $record->id }}" class="{{ $isSelected ? 'bg-zinc-100/70 dark:bg-zinc-800/60' : '' }}">
                        <td class="px-3 py-2 align-top">
                            <input
                                type="checkbox"
                                wire:click="toggleRecordSelection({{ $record->id }})"
                                @checked($isSelected)
                                class="rounded border-zinc-300 dark:border-zinc-600"
                                aria-label="انتخاب رکورد {{ $record->title ?: '#'.$record->id }}"
                            />
                        </td>

                        <td class="px-3 py-2 align-top text-xs text-neutral-500">
                            {{ $record->id }}
                        </td>

                        <td class="px-3 py-2 align-top">
                            @if ($showTrash)
                                {{ $record->title ?: '—' }}
                            @else
                            <a
                                href="{{ route('projects.records.show', [
                                    'current_team' => $team,
                                    'project' => $project,
                                    'record' => $record,
                                ]) }}"
                                wire:navigate
                                class="font-medium hover:underline"
                            >
                                {{ $record->title ?: '—' }}
                            </a>
                            @endif
                        </td>

                        @foreach ($columns as $column)
                            <td class="max-w-[260px] px-3 py-2 align-top" wire:key="cell-{{ $record->id }}-{{ $column['id'] }}">
                                @include('pages.projects.records.partials.field-value', ['field' => $rootsByKey->get($column['key'])?->get($column['occurrence'])])
                            </td>
                        @endforeach

                        <x-plugin-hook name="records.table.cell" :context="['record' => $record, 'project' => $project, 'team' => $team]" />
                        <td class="whitespace-nowrap px-3 py-2 align-top text-xs text-neutral-500">
                            {{ $record->created_at->toDateString() }}
                        </td>

                        <td class="whitespace-nowrap px-3 py-2 align-top text-xs text-neutral-500">
                            <time
                                datetime="{{ $record->updated_at->toIso8601String() }}"
                                title="{{ $record->updated_at->toDateTimeString() }}"
                                x-data="{
                                    ts: {{ $record->updated_at->timestamp }},
                                    now: {{ now()->timestamp }},
                                    timer: null,
                                    init() {
                                        this.timer = setInterval(() => {
                                            this.now = Math.floor(Date.now() / 1000);
                                        }, 1000);
                                    },
                                    destroy() {
                                        if (this.timer) clearInterval(this.timer);
                                    },
                                    get diff() {
                                        return Math.max(0, this.now - this.ts);
                                    },
                                    get label() {
                                        const d = this.diff;
                                        const fa = (n) => new Intl.NumberFormat('fa-IR').format(n);

                                        if (d < 60) return 'تازگی';
                                        if (d < 3600) return fa(d) + ' ثانیه پیش';
                                        if (d < 86400) return fa(Math.floor(d / 60)) + ' دقیقه پیش';
                                        if (d < 2592000) return fa(Math.floor(d / 86400)) + ' روز پیش';
                                        if (d < 31536000) return fa(Math.floor(d / 2592000)) + ' ماه پیش';

                                        return fa(Math.floor(d / 31536000)) + ' سال پیش';
                                    }
                                }"
                                x-text="label"
                            >{{ $record->updated_at->diffForHumans() }}</time>
                        </td>

                        <td class="px-3 py-2 align-top">
                            <div class="flex justify-end gap-1">
                                @if ($showTrash)
                                    @if ($rights['edit'])
                                    <flux:button
                                        size="sm"
                                        variant="ghost"
                                        icon="arrow-path"
                                        wire:click="restoreRecord({{ $record->id }})"
                                        title="بازیابی"
                                        aria-label="بازیابی رکورد {{ $record->title ?: '#'.$record->id }}"
                                    />
                                    @endif
                                @else
                                    <x-plugin-hook name="records.actions" :context="['record' => $record, 'project' => $project, 'team' => $team]" />
                                    <flux:button
                                        :href="route('projects.records.show', [
                                            'current_team' => $team,
                                            'project' => $project,
                                            'record' => $record,
                                        ])"
                                        variant="ghost"
                                        size="sm"
                                        icon="eye"
                                        title="مشاهده"
                                        aria-label="مشاهده رکورد {{ $record->title ?: '#'.$record->id }}"
                                        wire:navigate
                                    />
                                    @if ($rights['edit'])
                                    <flux:button
                                        :href="route(($rights['framework'] ?? false) ? 'framework.records.edit' : 'projects.records.edit', [
                                            'current_team' => $team,
                                            'project' => $project,
                                            'record' => $record,
                                        ])"
                                        variant="ghost"
                                        size="sm"
                                        icon="pencil"
                                        title="ویرایش"
                                        aria-label="ویرایش رکورد {{ $record->title ?: '#'.$record->id }}"
                                        wire:navigate
                                    />
                                    @endif
                                    @if ($rights['delete'])
                                    <button
                                        type="button"
                                        wire:click="openDeleteModal({{ $record->id }})"
                                        class="rounded p-1.5 text-red-600 hover:bg-zinc-100 dark:hover:bg-zinc-800"
                                        title="حذف"
                                        aria-label="حذف رکورد {{ $record->title ?: '#'.$record->id }}"
                                    >
                                        <flux:icon name="trash" class="size-4" />
                                    </button>
                                    @endif
                                @endif
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <x-plugin-hook name="records.table.footer" :context="['project' => $project ?? null, 'team' => $team ?? null]" />
</flux:card>
