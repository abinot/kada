<?php

use App\Models\ImportBatch;
use App\Models\Project;
use App\Models\Team;
use App\Services\RecordFields;
use App\Services\RecordImporter;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use App\Support\TeamContext;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

new #[Layout('layouts.app')] #[Title('ورود داده به پروژه')] class extends Component
{
    use WithFileUploads;

    public Team $team;
    public Project $project;

    public $file;
    #[Locked]
    public bool $showPreview = false;
    public string $errorMessage = '';

    #[Locked]
    public array $preview = [];

    public array $mapping = [];
    public bool $queueImport = false;
    public bool $currentOnly = true;

    public bool $confirmedBackup = false;
    public bool $preserveUuids = true;

    public function mount(Project $project): void
    {
        $this->team = TeamContext::resolve($project ?? null);
        abort_if(! $this->team, 403);
        abort_if($project->team_id !== $this->team->id, 404);
        $this->project = $project;
        $this->authorizeImport();
    }

    protected function authorizeImport(): void
    {
        $user = auth()->user();
        abort_unless($user?->can('view', $this->project) && $user->can('createRecord', $this->project), 403);
    }

    public function hydrate(): void
    {
        $this->authorizeImport();
    }

    protected function importOptions(): array
    {
        return ['preserve_uuids' => $this->preserveUuids, 'mapping' => $this->mapping, 'current_only' => $this->currentOnly];
    }

    protected function validateUpload(): void
    {
        $this->validate([
            'file' => ['required', 'file', 'max:51200', 'extensions:json,jsonl,ndjson,sqlite,sqlite3,db,csv'],
            'mapping' => ['array', 'list', 'max:500'],
            'mapping.*' => ['array:source,target,type'],
            'mapping.*.source' => ['required', 'string', 'max:100'],
            'mapping.*.target' => ['nullable', 'string', 'max:100'],
            'mapping.*.type' => ['required', 'string'],
        ], [
            'file.required' => 'فایلی بارگذاری نشده.', 'file.extensions' => 'فرمت فایل پشتیبانی نمی‌شود.',
            'file.max' => 'حجم فایل بیشتر از ۵۰ مگابایت است.',
        ]);
    }

    public function updatedFile(): void
    {
        $this->reset(['preview', 'mapping', 'showPreview', 'errorMessage', 'confirmedBackup']);
        $this->prevalidate();
        $this->mapping = array_map(fn (string $key): array => [
            'source' => $key, 'target' => $key, 'type' => 'auto',
        ], $this->preview['sources'] ?? []);
        $this->queueImport = ($this->preview['total'] ?? 0) > 500;
    }

    public function prevalidate(): void
    {
        $this->authorizeImport();
        $this->resetValidation();
        $this->validateUpload();
        $this->errorMessage = '';
        try {
            $this->preview = app(RecordImporter::class)->preview($this->file, $this->project, $this->importOptions(), false);
            $this->showPreview = true;
        } catch (InvalidArgumentException $exception) {
            $this->errorMessage = $exception->getMessage();
        }
    }

    public function import(): void
    {
        $this->authorizeImport();
        $this->validateUpload();
        if (! $this->confirmedBackup) {
            $this->addError('confirmedBackup', 'قبل از ورود داده باید تأیید کنی که بکاپ گرفته‌ای.');
            return;
        }

        try {
            $batch = app(RecordImporter::class)->importFile($this->project, $this->file, $this->importOptions(), $this->queueImport);
        } catch (ValidationException $exception) {
            $this->prevalidate();
            return;
        } catch (InvalidArgumentException $exception) {
            $this->errorMessage = $exception->getMessage();
            return;
        } catch (Throwable $exception) {
            if ($exception instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                throw $exception;
            }
            report($exception);
            $this->errorMessage = 'پردازش فایل ناموفق بود. وضعیت ورود داده را در تاریخچه بررسی کن.';
            return;
        }
        $message = $this->queueImport ? 'فایل برای پردازش در صف قرار گرفت.' : $batch->record_count.' رکورد با موفقیت وارد شد.';
        $this->cancel();
        Flux::toast(variant: 'success', text: $message);
        unset($this->importBatches);
    }

    public function cancel(): void
    {
        $this->resetValidation();
        $this->reset(['file', 'mapping', 'preview', 'showPreview', 'errorMessage', 'confirmedBackup', 'queueImport', 'currentOnly']);
    }

    public function revert(int $batchId): void
    {
        $this->authorizeImport();
        $batch = ImportBatch::where('project_id', $this->project->id)->where('operation', 'import')
            ->whereKey($batchId)
            ->firstOrFail();

        $count = app(RecordImporter::class)->revert($batch);

        unset($this->importBatches);
        Flux::toast(variant: 'success', text: "{$count} رکورد برگردانده شد.");
    }

    #[Computed]
    public function importBatches(): Collection
    {
        $importer = app(RecordImporter::class);

        return ImportBatch::where('project_id', $this->project->id)->where('operation', 'import')
            ->with(['user', 'project'])
            ->orderByDesc('id')
            ->limit(20)
            ->get()->each(function (ImportBatch $batch) use ($importer): void {
                $batch->can_revert = $importer->canRevert($batch, auth()->user());
            });
    }
};
?>

<div class="p-3 sm:p-4 md:p-6 space-y-4 md:space-y-6">
    {{-- هدر --}}
    <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4">
        <div>
            <flux:heading size="xl">ورود داده به پروژه</flux:heading>
            <flux:subheading>وارد کردن رکوردها به «{{ $project->name }}»</flux:subheading>
        </div>

        <flux:button
            :href="route('projects.records.index', ['current_team' => $team, 'project' => $project])"
            variant="ghost"
            icon="arrow-right"
            wire:navigate
        >
            بازگشت
        </flux:button>
    </div>

    {{-- هشدار --}}
    <flux:card class="border-amber-300 dark:border-amber-700 bg-amber-50 dark:bg-amber-900/20">
        <div class="flex items-start gap-3">
            <flux:icon name="exclamation-triangle" class="size-6 text-amber-600 flex-shrink-0" />
            <div class="flex-1 space-y-2">
                <flux:heading size="sm" class="text-amber-900 dark:text-amber-100">
                    قبل از ورود داده، بکاپ بگیر
                </flux:heading>
                <flux:text class="text-sm text-amber-800 dark:text-amber-200">
                    اگر ورود داده با داده‌های موجود تداخل کرد، می‌توانی از تاریخچه‌ی ورود داده‌ها کل آن دسته را برگردانی.
                    ولی احتیاط شرط عقل است.
                </flux:text>
            </div>
        </div>
    </flux:card>

    {{-- انتخاب فایل --}}
    @if (! $showPreview)
        <flux:card class="space-y-4">
            <flux:heading size="sm">انتخاب فایل</flux:heading>
            <flux:text class="text-sm text-neutral-500">
                فرمت‌های پشتیبانی‌شده: JSON، NDJSON، SQLite، CSV با سرستون و کدگذاری UTF-8. برای فایل‌های بزرگ NDJSON را انتخاب کن.
            </flux:text>

            <div class="border-2 border-dashed border-zinc-300 dark:border-zinc-600 rounded-lg p-8 text-center">
                <flux:icon name="cloud-arrow-up" class="size-12 text-zinc-400" />

                <input
                    type="file"
                    wire:model="file"
                    accept=".json,.ndjson,.jsonl,.sqlite,.sqlite3,.db,.csv"
                    class="mt-4 block text-sm"
                />

                <div wire:loading wire:target="file" class="mt-3 text-sm text-zinc-600">
                    در حال پردازش فایل...
                </div>
            </div>

            @error('file')
                <flux:text class="text-sm text-red-600">{{ $message }}</flux:text>
            @enderror

            @if ($errorMessage)
                <div class="p-3 bg-red-50 dark:bg-red-900/20 border border-red-300 dark:border-red-700 rounded-md">
                    <flux:text class="text-sm text-red-700 dark:text-red-300">
                        {{ $errorMessage }}
                    </flux:text>
                </div>
            @endif
        </flux:card>
    @endif

    {{-- پیش‌نمایش --}}
    @if ($showPreview)
        <flux:card class="space-y-4">
            <div class="flex items-center justify-between">
                <div>
                    <flux:heading size="lg">پیش‌نمایش ورود داده</flux:heading>
                    <flux:subheading>فرمت: {{ strtoupper($preview['format'] ?? 'unknown') }}</flux:subheading>
                </div>
                <flux:button variant="ghost" icon="x-mark" wire:click="cancel">
                    انصراف
                </flux:button>
            </div>

            <flux:error name="file" />
            <flux:error name="mapping" />
            @if ($errorMessage)
                <flux:text class="text-red-600">{{ $errorMessage }}</flux:text>
            @endif
            @if (! empty($preview['errors']))
                <div role="alert" class="space-y-1 rounded-md bg-red-50 p-3 text-sm text-red-800 dark:bg-red-950 dark:text-red-200">
                    <strong>{{ $preview['invalid_count'] }} سطر نامعتبر؛ تا رفع خطاها هیچ رکوردی وارد نمی‌شود.</strong>
                    @foreach ($preview['errors'] as $message)
                        <p wire:key="import-error-{{ $loop->index }}">{{ $message }}</p>
                    @endforeach
                    @if ($preview['invalid_count'] > 30)
                        <p>فقط ۳۰ خطای اول نمایش داده می‌شود.</p>
                    @endif
                </div>
            @endif
            <div class="space-y-3">
                <flux:heading size="sm">نگاشت ستون‌ها</flux:heading>
                <flux:text class="text-xs">کلیدهای اصلی را تغییر نام بده یا نوع و مقصد را تعیین کن. ستون‌هایی با نام مقصد یکسان جداگانه ذخیره می‌شوند.</flux:text>
                <div class="max-h-80 space-y-2 overflow-y-auto">
                    @foreach ($mapping as $index => $rule)
                        <div wire:key="mapping-{{ $index }}" class="grid items-center gap-2 sm:grid-cols-3">
                            <code class="break-all text-sm">{{ $rule['source'] }}</code>
                            <flux:input wire:model="mapping.{{ $index }}.target" aria-label="نام مقصد {{ $index + 1 }}" />
                            <flux:select wire:model="mapping.{{ $index }}.type" aria-label="نوع مقصد {{ $index + 1 }}">
                                <flux:select.option value="auto">خودکار</flux:select.option>
                                <flux:select.option value="title">عنوان رکورد</flux:select.option>
                                <flux:select.option value="note">یادداشت رکورد</flux:select.option>
                                <flux:select.option value="ignore">نادیده گرفتن</flux:select.option>
                                @foreach (\App\Services\RecordFields::TYPES as $type => $label)
                                    @if ($type !== 'attachment')
                                        <flux:select.option wire:key="map-type-{{ $index }}-{{ $type }}" value="{{ $type }}">{{ $label }}</flux:select.option>
                                    @endif
                                @endforeach
                            </flux:select>
                            <flux:error name="mapping.{{ $index }}.target" />
                        </div>
                    @endforeach
                </div>
                <flux:checkbox wire:model="currentOnly" label="همه‌ی رکوردها فقط به همین پروژه وارد شوند" description="اگر خاموش باشد، پروژهٔ مقصد در فایل میزکار بررسی می‌شود." />
                <flux:button size="sm" wire:click="prevalidate">بررسی دوباره و پیش‌نمایش نگاشت</flux:button>
            </div>

            {{-- آمار --}}
            <div class="grid grid-cols-2 md:grid-cols-4 gap-3">
                <div class="p-3 rounded-md border border-zinc-200 dark:border-zinc-700">
                    <div class="text-xs text-neutral-500">تعداد رکورد</div>
                    <div class="text-2xl font-bold mt-1">{{ number_format($preview['total'] ?? 0) }}</div>
                </div>
                <div class="p-3 rounded-md border border-zinc-200 dark:border-zinc-700">
                    <div class="text-xs text-neutral-500">کلیدهای یکتا</div>
                    <div class="text-2xl font-bold mt-1">{{ number_format($preview['unique_keys'] ?? 0) }}</div>
                </div>
                <div class="p-3 rounded-md border border-zinc-200 dark:border-zinc-700">
                    <div class="text-xs text-neutral-500">حداکثر عمق</div>
                    <div class="text-2xl font-bold mt-1">{{ $preview['max_depth'] ?? 0 }}</div>
                </div>
                <div class="p-3 rounded-md border {{ ($preview['duplicate_uuids'] ?? 0) > 0 ? 'border-amber-300 dark:border-amber-700 bg-amber-50 dark:bg-amber-900/20' : 'border-zinc-200 dark:border-zinc-700' }}">
                    <div class="text-xs text-neutral-500">UUID تکراری</div>
                    <div class="text-2xl font-bold mt-1">{{ number_format($preview['duplicate_uuids'] ?? 0) }}</div>
                </div>
            </div>

            @if (! empty($preview['has_nested']))
                <div class="flex items-center gap-2 text-sm text-zinc-700 dark:text-zinc-200 bg-zinc-100 dark:bg-zinc-800 p-2 rounded">
                    <flux:icon name="information-circle" class="size-4" />
                    این فایل شامل مقادیر تودرتو (درختی) است. ساختار درخت در ورود داده حفظ می‌شود.
                </div>
            @endif

            @if (($preview['duplicate_uuids'] ?? 0) > 0)
                <div class="flex items-center gap-2 text-sm text-amber-700 dark:text-amber-300 bg-amber-50 dark:bg-amber-900/20 p-2 rounded">
                    <flux:icon name="exclamation-triangle" class="size-4" />
                    {{ $preview['duplicate_uuids'] }} UUID تکراری در فایل وجود دارد. با گزینه‌ی «حفظ UUID»، موارد تکراری UUID جدید می‌گیرند.
                </div>
            @endif

            {{-- جدول کلیدها --}}
            @if (! empty($preview['key_stats']))
                <div>
                    <flux:heading size="sm" class="mb-2">کلیدها و فراوانی</flux:heading>
                    <div class="max-h-64 overflow-y-auto border border-zinc-200 dark:border-zinc-700 rounded-md">
                        <table class="w-full text-sm">
                            <thead class="bg-zinc-50 dark:bg-zinc-800 sticky top-0">
                                <tr>
                                    <th class="text-start px-3 py-2">کلید</th>
                                    <th class="text-start px-3 py-2">تعداد</th>
                                    <th class="text-start px-3 py-2">درصد</th>
                                </tr>
                            </thead>
                            <tbody>
                                @php $total = max($preview['total'] ?? 1, 1); @endphp
                                @foreach ($preview['key_stats'] as $key => $count)
                                    <tr class="border-t border-zinc-100 dark:border-zinc-800">
                                        <td class="px-3 py-1.5">
                                            <code class="text-xs bg-zinc-100 dark:bg-zinc-800 px-1.5 py-0.5 rounded">
                                                {{ $key }}
                                            </code>
                                        </td>
                                        <td class="px-3 py-1.5">{{ number_format($count) }}</td>
                                        <td class="px-3 py-1.5 text-neutral-500">
                                            {{ round(($count / $total) * 100, 1) }}%
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endif

            {{-- نمونه رکوردها --}}
            @if (! empty($preview['samples']))
                <div>
                    <flux:heading size="sm" class="mb-2">نمونه‌ی رکوردها (۵ تای اول)</flux:heading>
                    <div class="space-y-2 max-h-64 overflow-y-auto">
                        @foreach ($preview['samples'] as $i => $sample)
                            <div class="p-3 border border-zinc-200 dark:border-zinc-700 rounded-md text-xs">
                                <div class="flex items-center gap-2 mb-1">
                                    <span class="font-medium">#{{ $sample['line'] }}</span>
                                    @if (! empty($sample['title']))
                                        <span>{{ $sample['title'] }}</span>
                                    @endif
                                    @if (! empty($sample['uuid']))
                                        <code class="text-neutral-500">{{ \Illuminate\Support\Str::limit($sample['uuid'], 16) }}</code>
                                    @endif
                                </div>
                                <pre class="text-[10px] overflow-x-auto bg-zinc-50 dark:bg-zinc-900 p-2 rounded">{{ json_encode($sample['data'] ?? [], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) }}</pre>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif

            {{-- تنظیمات --}}
            <div class="space-y-3 pt-3 border-t border-zinc-200 dark:border-zinc-700">
                <flux:switch
                    wire:model="preserveUuids"
                    label="حفظ UUID اصلی"
                    description="اگر خاموش باشد، رکوردهای تکراری UUID جدید می‌گیرند."
                />

                <flux:checkbox wire:model="queueImport" label="ورود در پس‌زمینه (صف)" description="برای داده‌های حجیم؛ نتیجه را در تاریخچه ببین." />
                <flux:checkbox wire:model.live="confirmedBackup" label="تأیید می‌کنم که قبل از ورود داده بکاپ گرفته‌ام" />

                @error('confirmedBackup')
                    <flux:text class="text-sm text-red-600">{{ $message }}</flux:text>
                @enderror
            </div>

            {{-- دکمه‌های اقدام --}}
            <div class="flex justify-end gap-2 pt-3 border-t border-zinc-200 dark:border-zinc-700">
                <flux:button variant="ghost" wire:click="cancel">انصراف</flux:button>
                <flux:button
                    variant="primary"
                    icon="cloud-arrow-up"
                    wire:click="import"
                    :disabled="! $confirmedBackup || ! empty($preview['errors']) || $errorMessage !== ''"
                >
                    ورود {{ number_format($preview['total'] ?? 0) }} رکورد
                </flux:button>
            </div>
        </flux:card>
    @endif

    {{-- تاریخچه ورود داده‌ها --}}
    @if ($this->importBatches->isNotEmpty())
        <flux:card class="space-y-3">
            <flux:heading size="sm">تاریخچه‌ی ورود داده‌ها</flux:heading>
            @if ($this->importBatches->whereIn('status', ['processing', 'pending'])->isNotEmpty())
                <div wire:poll.8s></div>
            @endif

            @foreach ($this->importBatches as $batch)
                <div wire:key="batch-{{ $batch->id }}" class="flex items-center gap-3 p-3 rounded-md border border-zinc-200 dark:border-zinc-700">
                    <div class="flex-1 min-w-0">
                        <div class="flex items-center gap-2 flex-wrap">
                            <span class="font-medium text-sm">{{ $batch->original_filename }}</span>
                            <flux:badge size="sm" color="{{ match($batch->status) {
                                'completed' => 'green',
                                'reverted' => 'zinc',
                                'failed' => 'red',
                                default => 'amber',
                            } }}">
                                {{ match($batch->status) {
                                    'pending' => 'در صف',
                                    'completed' => 'تکمیل‌شده',
                                    'reverted' => 'برگردانده‌شده',
                                    'failed' => 'ناموفق',
                                    default => 'در حال پردازش',
                                } }}
                            </flux:badge>
                            <span class="text-xs text-neutral-500">{{ strtoupper($batch->format) }}</span>
                        </div>
                        <div class="text-xs text-neutral-500 mt-1">
                            {{ number_format($batch->record_count) }} رکورد
                            · توسط {{ $batch->user?->name ?? '—' }}
                            · {{ $batch->created_at->diffForHumans() }}
                        </div>
                        @if ($batch->status === 'failed')
                            <flux:text class="whitespace-pre-line text-sm text-red-600">{{ $batch->error_message }}</flux:text>
                        @endif
                    </div>

                    @if ($batch->can_revert)
                        <flux:button
                            size="sm"
                            variant="ghost"
                            icon="arrow-uturn-left"
                            class="text-red-600"
                            wire:click="revert({{ $batch->id }})"
                            wire:confirm="همه‌ی {{ $batch->record_count }} رکورد این ورود داده حذف می‌شوند. مطمئنی؟"
                        >
                            برگرداندن
                        </flux:button>
                    @elseif ($batch->status === 'reverted')
                        <flux:text class="text-xs text-neutral-500">
                            برگردانده‌شده {{ $batch->reverted_at?->diffForHumans() }}
                        </flux:text>
                    @endif
                </div>
            @endforeach
        </flux:card>
    @endif
</div>
