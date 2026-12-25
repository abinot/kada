<?php

use App\Models\Project;
use App\Models\Record;
use Flux\Flux;
use Livewire\Attributes\Computed;
use App\Support\TeamContext;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Plugins\Reminder\Concerns\HandlesReminderForm;

new #[Layout('layouts.app')] #[Title('رکورد جدید')] class extends Component
{
    use HandlesReminderForm;

    public $team;
    public Project $project;

    public string $title = '';
    public string $note = '';

    /**
     * @var array<int, array{key: string, value: mixed, type: string}>
     */
    public array $rows = [];

    public bool $showPostSaveModal = false;

    public ?int $savedRecordId = null;

    public string $afterSave = 'list';

    public bool $showDuplicateModal = false;

    public bool $duplicateConfirmed = false;

    /**
     * @var array{duplicate_keys: array<int, string>, exact_duplicates: array<int, string>, has_issues: bool}
     */
    public array $duplicateWarnings = [];

    public function mount(Project $project): void
    {
        $this->team = TeamContext::resolve($project ?? null);
        abort_if(! $this->team, 403);
        abort_if($project->team_id !== $this->team->id, 404);

        $this->project = $project;
        $this->addRow();
    }

    #[Computed]
    public function suggestedKeys(): array
    {
        return $this->project->keyFrequency(12);
    }

    public function addRow(): void
    {
        $this->rows[] = [
            'key' => '',
            'value' => '',
            'type' => 'string',
        ];
    }

    public function removeRow(int $index): void
    {
        unset($this->rows[$index]);
        $this->rows = array_values($this->rows);
    }

    public function pickKey(string $key): void
    {
        foreach ($this->rows as $i => $row) {
            if ($row['key'] === '') {
                $this->rows[$i]['key'] = $key;
                return;
            }
        }

        $this->rows[] = ['key' => $key, 'value' => '', 'type' => 'string'];
    }

    public function save(): void
    {
        $this->validate([
            'title' => 'nullable|string|max:255',
            'note' => 'nullable|string',
            'rows.*.key' => 'nullable|string|max:255', // |regex:/^[a-z][a-z0-9_.]*$/
            'rows.*.value' => 'nullable',
        ]);

        if ($this->wantsReminder()) {
            $this->validateReminderFields();
        }

        $analysis = $this->analyzeDuplicates();

        if ($analysis['has_issues'] && ! $this->duplicateConfirmed) {
            $this->duplicateWarnings = $analysis;
            $this->showDuplicateModal = true;

            return;
        }

        $record = Record::create([
            'title' => $this->title ?: null,
            'note' => $this->note ?: null,
        ]);

        $record->projects()->attach($this->project->id);

        $castedRows = array_map(fn (array $row) => [
            'key' => $row['key'],
            'value' => $this->castValue($row['value'], $row['type']),
            'type' => $row['type'],
        ], $this->rows);

        $record->syncRows($castedRows);

        if ($this->wantsReminder()) {
            $this->persistReminderFor($record);
        }

        $this->duplicateConfirmed = false;
        $this->duplicateWarnings = [];
        $this->showDuplicateModal = false;

        Flux::toast(variant: 'success', text: 'رکورد ساخته شد.');

        $this->savedRecordId = $record->id;
        $this->afterSave = 'list';
        $this->showPostSaveModal = true;
    }

    public function confirmDuplicateSave(string $strategy = 'keep_both'): void
    {
        $this->showDuplicateModal = false;
        $this->duplicateConfirmed = true;

        if ($strategy === 'keep_one') {
            $this->rows = $this->removeExactDuplicateRows($this->rows);
        }

        $this->save();
    }

    /**
     * @return array{duplicate_keys: array<int, string>, exact_duplicates: array<int, string>, has_issues: bool}
     */
    protected function analyzeDuplicates(): array
    {
        $counts = [];
        $seen = [];
        $exactDuplicates = [];

        foreach ($this->rows as $row) {
            $key = trim((string) ($row['key'] ?? ''));

            if ($key === '') {
                continue;
            }

            $counts[$key] = ($counts[$key] ?? 0) + 1;
            $signature = $key.'|'.serialize($row['value'] ?? null);

            if (isset($seen[$signature])) {
                $exactDuplicates[$key] = $key;
            }

            $seen[$signature] = true;
        }

        $duplicateKeys = array_keys(array_filter($counts, fn (int $count) => $count > 1));

        return [
            'duplicate_keys' => array_values($duplicateKeys),
            'exact_duplicates' => array_values($exactDuplicates),
            'has_issues' => $duplicateKeys !== [] || $exactDuplicates !== [],
        ];
    }

    /**
     * @param  array<int, array{key: string, value: mixed, type: string}>  $rows
     * @return array<int, array{key: string, value: mixed, type: string}>
     */
    protected function removeExactDuplicateRows(array $rows): array
    {
        $seen = [];
        $result = [];

        foreach ($rows as $row) {
            $key = trim((string) ($row['key'] ?? ''));
            $signature = $key.'|'.serialize($row['value'] ?? null);

            if ($key !== '' && isset($seen[$signature])) {
                continue;
            }

            if ($key !== '') {
                $seen[$signature] = true;
            }

            $result[] = $row;
        }

        return $result;
    }

    public function continueAfterSave(): void
    {
        if ($this->afterSave === 'stay' && $this->savedRecordId !== null) {
            $this->showPostSaveModal = false;

            $this->redirectRoute('projects.records.show', [
                'current_team' => $this->team,
                'project' => $this->project,
                'record' => $this->savedRecordId,
            ], navigate: true);

            return;
        }

        if ($this->afterSave === 'new') {
            $this->showPostSaveModal = false;
            $this->savedRecordId = null;
            $this->title = '';
            $this->note = '';
            $this->rows = [];
            $this->addRow();
            Flux::toast(variant: 'success', text: 'فرم برای ثبت رکورد جدید آماده است.');

            return;
        }

        $this->showPostSaveModal = false;

        $this->redirectRoute('projects.records.index', [
            'current_team' => $this->team,
            'project' => $this->project,
        ], navigate: true);
    }

    protected function castValue(mixed $value, string $type): mixed
    {
        return match ($type) {
            'integer' => $value === '' ? null : (int) $value,
            'decimal' => $value === '' ? null : (float) $value,
            'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            default => $value,
        };
    }
};
?>

<div class="w-full space-y-4 md:space-y-6">
    <div>
        <flux:heading size="xl">رکورد جدید</flux:heading>
        <flux:subheading>افزودن به «{{ $project->name }}»</flux:subheading>
    </div>

    @if (! empty($this->suggestedKeys))
        <flux:card>
            <flux:heading size="sm">کلیدهای پرتکرار در این پروژه</flux:heading>
            <flux:text class="text-sm text-neutral-500 mt-1">
                روی هر کلید بزن تا در اولین ردیف خالی اضافه شود.
            </flux:text>
            <div class="flex flex-wrap gap-2 mt-3">
                @foreach ($this->suggestedKeys as $key => $count)
                    <flux:button
                        type="button"
                        size="sm"
                        variant="outline"
                        wire:click="pickKey('{{ $key }}')"
                    >
                        {{ $key }}
                        <span class="text-xs text-neutral-400">({{ $count }})</span>
                    </flux:button>
                @endforeach
            </div>
        </flux:card>
    @endif

    <form wire:submit="save" class="space-y-6">
        <flux:card class="space-y-4">
            <flux:input wire:model="title" label="عنوان (اختیاری)" placeholder="مثلاً: رضا بهرامیان" />
            <flux:textarea wire:model="note" label="یادداشت (اختیاری)" rows="2" />
        </flux:card>

        <flux:card class="space-y-4">
            <flux:heading size="sm">مقادیر</flux:heading>

            @foreach ($rows as $i => $row)
                <div class="grid grid-cols-12 gap-2 items-start" wire:key="row-{{ $i }}">
                    <div class="col-span-12 sm:col-span-4">
                        <flux:input wire:model="rows.{{ $i }}.key" placeholder="name, phone, ..." />
                        @error("rows.{$i}.key")
                            <flux:text class="text-sm text-red-600 mt-1">{{ $message }}</flux:text>
                        @enderror
                    </div>

                    <div class="col-span-6 sm:col-span-3">
                        <flux:select wire:model.live="rows.{{ $i }}.type">
                            <flux:select.option value="string">متن</flux:select.option>
                            <flux:select.option value="text">متن بلند</flux:select.option>
                            <flux:select.option value="integer">عدد</flux:select.option>
                            <flux:select.option value="decimal">اعشاری</flux:select.option>
                            <flux:select.option value="boolean">بله/خیر</flux:select.option>
                        </flux:select>
                    </div>

                    <div class="col-span-5 sm:col-span-4">
                        @if ($row['type'] === 'boolean')
                            <flux:switch wire:model="rows.{{ $i }}.value" />
                        @elseif ($row['type'] === 'text')
                            <flux:textarea wire:model="rows.{{ $i }}.value" rows="2" />
                        @else
                            <flux:input
                                wire:model="rows.{{ $i }}.value"
                                type="{{ match ($row['type']) {
                                    'integer', 'decimal' => 'number',
                                    default => 'text',
                                } }}"
                            />
                        @endif
                    </div>

                    <div class="col-span-1">
                        <flux:button
                            type="button"
                            variant="ghost"
                            icon="x-mark"
                            wire:click="removeRow({{ $i }})"
                            class="text-red-600"
                        />
                    </div>
                </div>
            @endforeach

            <flux:button type="button" variant="outline" icon="plus" wire:click="addRow">
                افزودن مقدار
            </flux:button>
        </flux:card>

        @include('partials.reminder-fields')
        <x-plugin-hook name="records.create.form" :context="['project' => $project, 'team' => $team]" />

        <div class="flex gap-2 justify-end">
            <flux:modal.trigger name="confirm-cancel-create">
                <flux:button type="button" variant="ghost">انصراف</flux:button>
            </flux:modal.trigger>
            <flux:button type="submit" variant="primary">ذخیره</flux:button>
        </div>
    </form>

    <flux:modal name="duplicate-rows-warning" wire:model="showDuplicateModal" class="max-w-md">
        <div class="space-y-4">
            <div>
                <flux:heading size="lg">کلید تکراری داری</flux:heading>
                <flux:text class="mt-1">قبل از ذخیره حواست باشد:</flux:text>
            </div>

            @if (! empty($duplicateWarnings['duplicate_keys']))
                <div class="p-3 rounded-md bg-amber-50 dark:bg-amber-900/20 text-sm text-amber-800 dark:text-amber-200 space-y-1">
                    <div class="font-medium">چند فیلد با کلید تکراری داری:</div>
                    <div class="flex flex-wrap gap-1">
                        @foreach ($duplicateWarnings['duplicate_keys'] as $duplicateKey)
                            <code class="px-1.5 py-0.5 rounded bg-white/70 dark:bg-zinc-900/50">{{ $duplicateKey }}</code>
                        @endforeach
                    </div>
                </div>
            @endif

            @if (! empty($duplicateWarnings['exact_duplicates']))
                <div class="p-3 rounded-md bg-red-50 dark:bg-red-900/20 text-sm text-red-800 dark:text-red-200 space-y-1">
                    <div class="font-medium">دو یا چند فیلد با کلید و مقدار کاملاً یکسان داری:</div>
                    <div class="flex flex-wrap gap-1">
                        @foreach ($duplicateWarnings['exact_duplicates'] as $duplicateKey)
                            <code class="px-1.5 py-0.5 rounded bg-white/70 dark:bg-zinc-900/50">{{ $duplicateKey }}</code>
                        @endforeach
                    </div>
                    <div class="text-xs">می‌توانی هر دو را نگه داری یا فقط یکی را ذخیره کنی.</div>
                </div>
            @endif

            <div class="flex flex-wrap justify-end gap-2">
                <flux:button type="button" variant="ghost" wire:click="$set('showDuplicateModal', false)">
                    برگردم و ویرایش کنم
                </flux:button>
                @if (! empty($duplicateWarnings['exact_duplicates']))
                    <flux:button type="button" variant="outline" wire:click="confirmDuplicateSave('keep_one')">
                        فقط یکی را نگه دار
                    </flux:button>
                @endif
                <flux:button type="button" variant="primary" wire:click="confirmDuplicateSave('keep_both')">
                    ادامه و ذخیره همه
                </flux:button>
            </div>
        </div>
    </flux:modal>

    <flux:modal name="post-save-choice" wire:model="showPostSaveModal" class="max-w-md">
        <div class="space-y-4">
            <div>
                <flux:heading size="lg">رکورد ثبت شد</flux:heading>
                <flux:text class="mt-1">قدم بعدی را انتخاب کن:</flux:text>
            </div>

            <flux:radio.group wire:model="afterSave" label="بعد از ثبت کجا بروم؟">
                <flux:radio
                    value="stay"
                    label="ماندن در همین رکورد"
                    description="مشاهده رکوردی که تازه ثبت شد"
                />
                <flux:radio
                    value="new"
                    label="آماده‌سازی برای ثبت رکورد جدید"
                    description="فرم خالی می‌شود تا سریع رکورد بعدی را بنویسی"
                />
                <flux:radio
                    value="list"
                    label="رفتن به فهرست رکوردهای پروژه"
                    description="گزینه پیش‌فرض"
                />
            </flux:radio.group>

            <div class="flex justify-end">
                <flux:button type="button" variant="primary" wire:click="continueAfterSave">
                    ادامه
                </flux:button>
            </div>
        </div>
    </flux:modal>

    <flux:modal name="confirm-cancel-create" class="max-w-sm">
        <div class="space-y-4">
            <flux:heading size="lg">انصراف از ثبت</flux:heading>
            <flux:text>تغییرات ثبت‌نشده از بین می‌روند. مطمئنی؟</flux:text>
            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="filled">بمانم</flux:button>
                </flux:modal.close>
                <flux:button
                    variant="danger"
                    :href="route('projects.records.index', ['current_team' => $team, 'project' => $project])"
                    wire:navigate
                >
                    بله، خارج شو
                </flux:button>
            </div>
        </div>
    </flux:modal>
</div>