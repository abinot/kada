<div class="p-2 sm:p-4 md:p-6 space-y-4 md:space-y-6">
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <flux:heading size="xl">{{ $record ? 'ویرایش رکورد با چهارچوب' : 'ثبت رکورد با چهارچوب' }}</flux:heading>
            <flux:subheading>{{ $record ? 'ویرایش رکورد در' : 'افزودن به' }} «{{ $project->name }}»</flux:subheading>
        </div>
        <div class="flex gap-2 flex-wrap">
            <flux:button
                :href="route('framework.templates', ['current_team' => $team])"
                variant="outline"
                icon="rectangle-stack"
                size="sm"
                wire:navigate
            >
                مدیریت چهارچوب‌ها
            </flux:button>
            @if ($record)
                <flux:button
                    :href="route('projects.records.edit', ['current_team' => $team, 'project' => $project, 'record' => $record])"
                    variant="outline"
                    icon="pencil"
                    size="sm"
                    wire:navigate
                >
                    ویرایش آزاد
                </flux:button>
            @else
                <flux:button
                    :href="route('projects.records.create', ['current_team' => $team, 'project' => $project])"
                    variant="outline"
                    icon="plus"
                    size="sm"
                    wire:navigate
                >
                    ثبت آزاد
                </flux:button>
            @endif
        </div>
    </div>

    @if ($accessError !== '')
        <flux:card class="border-red-200">
            <flux:text class="text-red-600">{{ $accessError }}</flux:text>
        </flux:card>
    @elseif ($templates === [])
        <flux:card class="space-y-4 text-center py-8">
            <flux:heading size="lg">هنوز چهارچوبی نساخته‌ای</flux:heading>
            <flux:text>برای ثبت سریع‌تر، اول یک چهارچوب در این تیم بساز.</flux:text>
            <div>
                <flux:button
                    :href="route('framework.templates', ['current_team' => $team])"
                    variant="primary"
                    wire:navigate
                >
                    ساخت چهارچوب
                </flux:button>
            </div>
        </flux:card>
    @else
        <form wire:submit="save" class="space-y-6">
            <flux:card class="space-y-4">
                <flux:select wire:model.live="templateId" label="چهارچوب">
                    @foreach ($templates as $template)
                        <flux:select.option value="{{ $template['id'] }}">{{ $template['name'] }}</flux:select.option>
                    @endforeach
                </flux:select>

                @if ($formError !== '')
                    <div class="rounded-lg border border-red-200 bg-red-50 dark:bg-red-900/10 p-3">
                        <flux:text class="text-sm text-red-600">{{ $formError }}</flux:text>
                    </div>
                @endif

                <div class="grid grid-cols-12 gap-3">
                    <div class="col-span-12 sm:col-span-5">
                        <flux:input wire:model="title" label="عنوان (اختیاری)" placeholder="مثلاً: کار امروز" />
                        @error('title')
                            <flux:text class="text-sm text-red-600 mt-1">{{ $message }}</flux:text>
                        @enderror
                    </div>
                    <div class="col-span-12 sm:col-span-7">
                        <flux:input wire:model="note" label="یادداشت (اختیاری)" />
                        @error('note')
                            <flux:text class="text-sm text-red-600 mt-1">{{ $message }}</flux:text>
                        @enderror
                    </div>
                </div>
            </flux:card>

            @php $template = $this->selectedTemplate(); @endphp

            @if ($template)
                <flux:card class="space-y-4">
                    <flux:heading size="sm">مقادیر «{{ $template['name'] }}»</flux:heading>

                    @foreach ($template['fields'] as $field)
                        @php
                            $key = $field['key'];
                            $type = $field['type'];
                            $label = $field['label'].($field['required'] ? ' *' : '');
                            $suggestions = $this->suggestions[$key] ?? [];
                        @endphp

                        <div class="space-y-2" wire:key="field-{{ $key }}">
                            @if ($type === 'boolean')
                                <flux:switch wire:model="values.{{ $key }}" :label="$label" />
                            @elseif ($type === 'text')
                                <flux:textarea wire:model="values.{{ $key }}" :label="$label" rows="3" />
                            @elseif ($type === 'json')
                                <flux:textarea wire:model="values.{{ $key }}" :label="$label" rows="3" placeholder='{"a": 1}' />
                            @else
                                <flux:input
                                    wire:model="values.{{ $key }}"
                                    :label="$label"
                                    type="{{ match ($type) {
                                        'integer', 'decimal' => 'number',
                                        'date' => 'date',
                                        'datetime' => 'datetime-local',
                                        default => 'text',
                                    } }}"
                                    step="{{ $type === 'decimal' ? 'any' : null }}"
                                />
                            @endif

                            @error('values.'.$key)
                                <flux:text class="text-sm text-red-600">{{ $message }}</flux:text>
                            @enderror

                            @if ($suggestions !== [])
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <flux:text class="text-xs text-neutral-500">پیشنهاد:</flux:text>
                                    @foreach ($suggestions as $suggestion)
                                        <flux:button
                                            type="button"
                                            size="xs"
                                            variant="outline"
                                            wire:click="fillValue('{{ $key }}', @js($suggestion['value']))"
                                        >
                                            {{ $suggestion['value'] }}
                                            <span class="text-neutral-400">({{ $suggestion['count'] }})</span>
                                        </flux:button>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    @endforeach
                </flux:card>
            @endif

            @include('partials.reminder-fields')
            <x-plugin-hook name="forms.framework.record.extra" :context="['project' => $project, 'team' => $team]" />

            <div class="flex gap-2 justify-end">
                <flux:button
                    type="button"
                    variant="ghost"
                    :href="$record
                        ? route('projects.records.show', ['current_team' => $team, 'project' => $project, 'record' => $record])
                        : route('projects.show', ['current_team' => $team, 'project' => $project])"
                    wire:navigate
                >
                    انصراف
                </flux:button>
                <flux:button type="submit" variant="primary">{{ $record ? 'ذخیره تغییرات' : 'ذخیره رکورد' }}</flux:button>
            </div>
        </form>
    @endif
</div>
