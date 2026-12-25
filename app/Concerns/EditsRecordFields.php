<?php

namespace App\Concerns;

use App\Models\Record;
use App\Services\RecordFields;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\WithFileUploads;
use Plugins\Framework\FrameworkService;
use Throwable;

trait EditsRecordFields
{
    use WithFileUploads;

    public string $title = '';

    public string $note = '';

    public array $rows = [];

    public bool $showDuplicateModal = false;

    #[Locked]
    public bool $duplicateConfirmed = false;

    #[Locked]
    public array $duplicateWarnings = [];

    public array $uploads = [];

    public string $relationSearch = '';

    protected function authorizeForm(): void
    {
        $user = auth()->user();
        abort_unless($user?->can('view', $this->project), 403);
        if (isset($this->record)) {
            abort_unless($this->project->activeRecords()->whereKey($this->record->id)->exists(), 404);
        }
        abort_unless(isset($this->record)
            ? $user->can('updateRecord', [$this->project, $this->record])
            : $user->can('createRecord', $this->project), 403);
    }

    public function hydrate(): void
    {
        $this->authorizeForm();
    }

    #[Computed]
    public function relationOptions(): Collection
    {
        $ids = collect($this->rows)->where('type', 'relation')->pluck('value')->filter(fn (mixed $id): bool => is_numeric($id));
        $search = trim($this->relationSearch);

        $base = $this->project->activeRecords()->where('records.id', '!=', $this->record->id ?? 0);
        $options = (clone $base)
            ->where(function ($query) use ($search): void {
                $query->where('records.title', 'like', '%'.$search.'%');
                if (ctype_digit($search)) {
                    $query->orWhere('records.id', $search);
                }
            })->orderBy('records.id')->limit(100)->get(['records.id', 'records.title']);
        $missing = $ids->diff($options->modelKeys());

        return $missing->isEmpty() ? $options : $options->merge($base->whereIn('records.id', $missing)->get(['records.id', 'records.title']));
    }

    public function addRow(): void
    {
        $this->rows[] = ['key' => '', 'value' => '', 'type' => 'string'];
    }

    public function removeRow(int $index): void
    {
        $removed = [$this->rows[$index]['id'] ?? -1];
        $rows = $uploads = [];
        foreach ($this->rows as $i => $row) {
            if ($i === $index || in_array($row['parent_id'] ?? null, $removed, true)) {
                if (isset($row['id'])) {
                    $removed[] = $row['id'];
                }

                continue;
            }
            if (isset($this->uploads[$i])) {
                $uploads[count($rows)] = $this->uploads[$i];
            }
            $rows[] = $row;
        }
        $this->rows = $rows;
        $this->uploads = $uploads;
    }

    protected function saveForm(?Record $record = null): ?Record
    {
        $this->authorizeForm();
        $this->validate([
            'title' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:16000'],
            'rows' => ['array', 'list'],
            'rows.*' => ['array'],
            'rows.*.key' => ['nullable', 'string', 'max:100'],
            'rows.*.type' => ['required', 'string'],
            'rows.*.id' => ['sometimes', 'integer'],
            'uploads.*' => ['required', 'file', 'max:10240', 'mimes:jpg,jpeg,png,webp,pdf,txt,csv', 'extensions:jpg,jpeg,png,webp,pdf,txt,csv'],
        ], [
            'uploads.*.mimes' => 'فقط تصویر، PDF، متن ساده و CSV قابل بارگذاری است.',
            'uploads.*.extensions' => 'پسوند فایل مجاز نیست.',
            'uploads.*.max' => 'حجم هر فایل حداکثر ۱۰ مگابایت است.',
            'rows.*.key.max' => 'کلید نباید بیشتر از ۱۰۰ نویسه باشد.',
        ]);
        if ($this->wantsReminder()) {
            $this->validateReminderFields();
        }

        $stored = [];
        try {
            return DB::transaction(function () use ($record, &$stored): ?Record {
                $before = null;
                if ($record) {
                    $record = $this->project->activeRecords()->whereKey($record->id)->lockForUpdate()->firstOrFail();
                    abort_unless(auth()->user()->can('updateRecord', [$this->project, $record]), 403);
                    abort_if(app(FrameworkService::class)->hasAppliedTemplate($record), 403);
                    $before = $record->historySnapshot();
                    if ($this->revision !== hash('sha256', serialize($before))) {
                        throw ValidationException::withMessages([
                            'revision' => 'این رکورد از زمان باز شدن فرم تغییر کرده است. برای دیدن تغییرات، صفحه را دوباره بارگذاری کن.',
                        ]);
                    }
                }
                $fields = new RecordFields;
                $rows = $fields->validateRows($this->project, $this->rows, $record, $this->uploads);
                $analysis = $this->analyzeDuplicates();
                if ($analysis['has_issues'] && ! $this->duplicateConfirmed) {
                    $this->duplicateWarnings = $analysis;
                    $this->showDuplicateModal = true;

                    return null;
                }

                $attributes = [
                    'title' => $this->title !== '' ? $this->title : null,
                    'note' => $this->note !== '' ? $this->note : null,
                ];
                if ($record) {
                    $record->update($attributes);
                } else {
                    $record = Record::create($attributes);
                    $record->projects()->attach($this->project->id, ['added_by' => auth()->id()]);
                }
                $fields->persist($record, $rows, $this->uploads, $stored);
                if ($this->wantsReminder()) {
                    $this->persistReminderFor($record);
                }
                if ($before !== null) {
                    if ($record->logChanges($before)) {
                        $record->touch();
                    }
                } else {
                    $record->completeInitialHistory();
                }
                $this->duplicateConfirmed = false;
                $this->duplicateWarnings = [];
                $this->showDuplicateModal = false;

                return $record;
            });
        } catch (Throwable $exception) {
            if ($stored !== []) {
                Storage::disk('local')->delete($stored);
            }
            throw $exception;
        }
    }

    public function confirmDuplicateSave(string $strategy = 'keep_both'): void
    {
        $this->showDuplicateModal = false;
        $this->duplicateConfirmed = true;
        if ($strategy === 'keep_one') {
            $this->analyzeDuplicates(true);
        }
        $this->save();
    }

    /** @return array{duplicate_keys: list<string>, exact_duplicates: list<string>, has_issues: bool} */
    protected function analyzeDuplicates(bool $removeExact = false): array
    {
        $counts = $seen = $exact = $remove = [];
        $parents = array_column($this->rows, 'parent_id');
        foreach ($this->rows as $i => $row) {
            $key = trim((string) ($row['key'] ?? ''));
            if ($key === '' || isset($row['parent_id'])) {
                continue;
            }
            $counts[$key] = ($counts[$key] ?? 0) + 1;
            if ($row['type'] === 'attachment' || (isset($row['id']) && in_array($row['id'], $parents, true))) {
                continue;
            }
            $signature = serialize([$key, $row['type'], $row['value'] ?? null]);
            if (isset($seen[$signature])) {
                $exact[$key] = $key;
                $remove[] = $i;
            }
            $seen[$signature] = true;
        }
        if ($removeExact) {
            foreach (array_reverse($remove) as $i) {
                $this->removeRow($i);
            }
        }
        $duplicates = array_keys(array_filter($counts, fn (int $count): bool => $count > 1));

        return ['duplicate_keys' => $duplicates, 'exact_duplicates' => array_values($exact), 'has_issues' => $duplicates !== []];
    }
}
