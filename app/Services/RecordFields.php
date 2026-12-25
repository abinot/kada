<?php

namespace App\Services;

use App\Models\Project;
use App\Models\Record;
use App\Models\RecordValue;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

class RecordFields
{
    public const TYPES = [
        'string' => 'متن', 'text' => 'متن بلند', 'integer' => 'عدد صحیح', 'decimal' => 'اعشاری',
        'boolean' => 'بله/خیر', 'date' => 'تاریخ', 'datetime' => 'تاریخ و ساعت',
        'attachment' => 'پیوست', 'relation' => 'ارتباط با رکورد', 'formula' => 'فرمول', 'json' => 'JSON',
    ];

    public static function normalize(mixed $value, string $type): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($value instanceof DateTimeInterface) {
            $value = $value->format($type === 'date' ? 'Y-m-d' : 'Y-m-d H:i:s');
        }
        if (! is_scalar($value)) {
            throw new InvalidArgumentException('مقدار فیلد معتبر نیست.');
        }
        if ($type === 'boolean') {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? throw new InvalidArgumentException('مقدار باید بله یا خیر باشد.');
        }
        if (is_bool($value)) {
            throw new InvalidArgumentException('نوع مقدار با فیلد سازگار نیست.');
        }
        $text = (string) $value;
        if (strlen($text) > 65535) {
            throw new InvalidArgumentException('حجم مقدار بیشتر از حد مجاز است.');
        }
        if (in_array($type, ['integer', 'decimal'], true)) {
            if (is_float($value) && is_finite($value) && $type === 'decimal' && round($value, 6) === $value) {
                $text = number_format($value, 6, '.', '');
            }
            $text = strtr(trim($text), array_combine(mb_str_split('۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩٫'), str_split('01234567890123456789.')));
            $pattern = $type === 'integer' ? '/^[+-]?\d{1,14}$/D' : '/^[+-]?(?:\d{1,14}(?:\.\d{1,6})?|\.\d{1,6})$/D';
            if (! preg_match($pattern, $text)) {
                throw new InvalidArgumentException($type === 'integer' ? 'عدد صحیح با حداکثر ۱۴ رقم وارد کن.' : 'عدد معتبر با حداکثر ۱۴ رقم صحیح و ۶ رقم اعشار وارد کن.');
            }

            return $type === 'integer' ? (int) $text : $text;
        }
        if (in_array($type, ['date', 'datetime'], true)) {
            $text = str_replace('T', ' ', $text);
            $format = $type === 'date' ? 'Y-m-d' : (strlen($text) === 16 ? 'Y-m-d H:i' : 'Y-m-d H:i:s');
            $date = str_contains($text, "\0") ? false : DateTimeImmutable::createFromFormat('!'.$format, $text);
            if (! $date || $date->format($format) !== $text || (int) $date->format('Y') < 1000) {
                throw new InvalidArgumentException('تاریخ یا زمان معتبر نیست.');
            }

            return $date->format($type === 'date' ? 'Y-m-d' : 'Y-m-d H:i:s');
        }
        if ($type === 'json' && ! json_validate($text)) {
            throw new InvalidArgumentException('مقدار JSON معتبر نیست.');
        }

        return $text;
    }

    /**
     * @param  list<array{key?: string, type?: string, value?: mixed, id?: int}>  $rows
     * @param  array<int, UploadedFile>  $uploads
     * @return array<int, array<string, mixed>>
     */
    public function validateRows(Project $project, array $rows, ?Record $record, array $uploads = [], bool $bulk = false): array
    {
        $prefix = $bulk ? 'bulkEditRows' : 'rows';
        $existing = $record?->values->keyBy('id') ?? collect();
        $validated = [];
        $errors = [];
        $ids = [];
        $numbers = [];
        $relations = [];

        foreach ($rows as $i => $row) {
            $key = trim($row['key'] ?? '');
            $type = $row['type'] ?? 'string';
            $value = $row['value'] ?? null;
            $node = $existing->get($row['id'] ?? 0);
            if (isset($row['id']) && (! $node || isset($ids[$node->id]))) {
                $errors["{$prefix}.{$i}.key"] = 'این فیلد دیگر در رکورد نیست. صفحه را تازه کن.';

                continue;
            }
            if ($node) {
                $ids[$node->id] = true;
            }
            if ($key === '' && ! $node && ($value === null || $value === '') && ! isset($uploads[$i])) {
                continue;
            }
            if ($key === '' || str_contains($key, "\0") || ($node?->parent_id && $key !== $node->key)) {
                $errors["{$prefix}.{$i}.key"] = 'کلید معتبر وارد کن. کلید زیرمجموعه قابل تغییر نیست.';

                continue;
            }
            if (! isset(self::TYPES[$type]) || ($bulk && in_array($type, ['formula', 'attachment', 'relation'], true))) {
                $errors["{$prefix}.{$i}.type"] = 'نوع فیلد معتبر نیست.';

                continue;
            }

            try {
                if ($type === 'attachment') {
                    $file = $uploads[$i] ?? null;
                    if (! $file && ! $node?->attachment_token) {
                        throw new InvalidArgumentException('یک فایل برای پیوست انتخاب کن.');
                    }
                    $value = $file ? mb_substr(preg_replace('/[\x00-\x1f\x7f\/\\\\]/', '_', $file->getClientOriginalName()), 0, 255) : $node->value_string;
                } else {
                    $value = self::normalize($type === 'boolean' && $value === '' ? false : $value, $type);
                }
                if ($type === 'relation') {
                    if (! ctype_digit((string) $value) || (int) $value < 1 || (int) $value === $record?->id) {
                        throw new InvalidArgumentException('رکورد مرتبط باید در همین پروژه باشد.');
                    }
                    $relations[$i] = (int) $value;
                }
                if (in_array($type, ['integer', 'decimal'], true) && $value !== null && ! $node?->parent_id) {
                    $numbers[$key][] = $value;
                }
                $validated[$i] = compact('key', 'type', 'value', 'node');
            } catch (InvalidArgumentException $exception) {
                $errors["{$prefix}.{$i}.value"] = $exception->getMessage();
            }
        }

        if ($relations !== []) {
            $allowed = $project->activeRecords()->whereIn('records.id', $relations)->pluck('records.id')->all();
            foreach (array_diff($relations, $allowed) as $i => $id) {
                $errors["{$prefix}.{$i}.value"] = 'رکورد مرتبط باید در همین پروژه باشد.';
            }
        }
        foreach ($validated as $i => $row) {
            $parent = $row['node']->parent_id ?? null;
            if ($parent !== null && ! isset($ids[$parent])) {
                $errors["{$prefix}.{$i}.key"] = 'برای نگهداری زیرکلید، والد آن را هم نگه دار.';
            }
            if ($row['type'] === 'formula') {
                try {
                    $validated[$i]['result'] = (new RecordFormula)->evaluate((string) $row['value'], $numbers);
                } catch (InvalidArgumentException $exception) {
                    $errors["{$prefix}.{$i}.value"] = $exception->getMessage();
                }
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $validated;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int, UploadedFile>  $uploads
     * @param  list<string>  $stored
     */
    public function persist(Record $record, array $rows, array $uploads, array &$stored): void
    {
        $keep = [];
        $nextOrder = 0;
        foreach ($rows as $row) {
            if ($row['node'] && $row['node']->isRoot()) {
                $nextOrder = max($nextOrder, $row['node']->sort_order + 1);
            }
        }
        foreach ($rows as $i => $row) {
            /** @var RecordValue $node */
            $node = $row['node'] ?? $record->values()->make();
            $node->key = $row['key'];
            if (! $node->exists) {
                $node->sort_order = $nextOrder++;
            }
            if ($row['type'] === 'attachment' && isset($uploads[$i])) {
                $node->attachment_token = (string) Str::uuid();
                $path = $node->attachmentPath($record);
                if (! Storage::disk('local')->putFileAs(dirname($path), $uploads[$i], basename($path), 'private')) {
                    throw new RuntimeException('ذخیرهٔ پیوست ناموفق بود.');
                }
                $stored[] = $path;
            }
            $node->updateValue($row['value'], $row['type'], $row['result'] ?? null);
            $keep[] = $node->id;
        }
        $record->values()->whereNotIn('id', $keep)->delete();
        $record->unsetRelation('values')->unsetRelation('rootValues');
    }
}
