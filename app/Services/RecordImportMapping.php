<?php

namespace App\Services;

use App\Models\Project;
use Illuminate\Support\Str;
use InvalidArgumentException;

class RecordImportMapping
{
    /** @var array<string, array{target: string, type: string}> */
    private array $rules = [];

    /** @var array<string, string> */
    public array $sources = [];

    /** @param  array<int, mixed>  $mapping  Untrusted column rules from the form. */
    public function __construct(array $mapping = [])
    {
        foreach ($mapping as $rule) {
            if (! is_array($rule) || ! is_string($rule['source'] ?? null) || ! is_string($rule['target'] ?? '') || ! is_string($rule['type'] ?? null)) {
                throw new InvalidArgumentException('نگاشت ستون‌ها معتبر نیست.');
            }
            $type = $rule['type'];
            $source = $rule['source'];
            $target = trim($rule['target'] ?? '');
            if ($type === 'attachment' || ! in_array($type, ['auto', 'title', 'note', 'ignore', ...array_keys(RecordFields::TYPES)], true)
                || isset($this->rules[$source]) || mb_strlen($target) > 100) {
                throw new InvalidArgumentException('نام، نوع یا تکرار ستون در نگاشت معتبر نیست.');
            }
            $this->rules[$source] = compact('type', 'target');
        }
    }

    /** @return array{uuid: ?string, title: ?string, note: ?string, rows: list<array<string,mixed>>} */
    public function map(mixed $row, ?Project $project): array
    {
        if (! is_array($row) || array_is_list($row) || ! mb_check_encoding($row, 'UTF-8')) {
            throw new InvalidArgumentException('هر سطر باید یک رکورد با کدگذاری UTF-8 باشد.');
        }
        $uuid = $row['uuid'] ?? null;
        if ($uuid === '') {
            $uuid = null;
        }
        if ($uuid !== null && (! is_string($uuid) || ! Str::isUuid($uuid))) {
            throw new InvalidArgumentException('شناسهٔ UUID معتبر نیست.');
        }
        $output = ['uuid' => $uuid, 'title' => $row['title'] ?? null, 'note' => $row['note'] ?? null, 'rows' => []];
        $positions = $numbers = $children = [];
        foreach ($this->fields($row) as $index => $field) {
            if (! is_array($field) || ! is_string($field['key'] ?? null) || ! is_string($field['type'] ?? 'auto')) {
                throw new InvalidArgumentException('ساختار فیلد '.($index + 1).' معتبر نیست.');
            }
            $source = trim($field['key']);
            $value = $field['value'] ?? null;
            $parent = $field['parent'] ?? null;
            if ($parent !== null && (! is_int($parent) || $parent < 0 || $parent >= $index)) {
                throw new InvalidArgumentException("والد «{$source}» معتبر نیست.");
            }
            if ($parent !== null && ! isset($positions[$parent])) {
                continue;
            }
            $parent = $parent === null ? null : $positions[$parent];
            $depth = $parent === null ? 0 : $output['rows'][$parent]['depth'] + 1;
            if ($depth > 15) {
                throw new InvalidArgumentException('عمق درخت بیشتر از ۱۵ سطح است.');
            }
            if ($parent === null && count($this->sources) < 500 && mb_strlen($source) <= 100) {
                $this->sources[$source] = $source;
            }
            $rule = $parent === null ? ($this->rules[$source] ?? null) : null;
            $type = $rule['type'] ?? 'auto';
            if ($type === 'ignore') {
                continue;
            }
            if ($type === 'title' || $type === 'note') {
                if ($output[$type] !== null && $output[$type] !== '') {
                    throw new InvalidArgumentException("برای «{$type}» بیش از یک مقدار تعیین شده است.");
                }
                $output[$type] = $value;

                continue;
            }
            $key = ($rule['target'] ?? '') !== '' ? $rule['target'] : $source;
            if ($key === '' || mb_strlen($key) > 100 || str_contains($key, "\0")) {
                throw new InvalidArgumentException('نام کلید باید بین ۱ و ۱۰۰ نویسه باشد.');
            }
            if ($parent !== null && isset($children[$parent][mb_strtolower($key)])) {
                throw new InvalidArgumentException("زیرکلید «{$key}» تکراری است.");
            }
            $children[$parent][mb_strtolower($key)] = true;
            if ($type === 'auto') {
                $type = $field['type'] ?? 'auto';
            }
            if ($type === 'auto') {
                $type = match (true) {
                    is_bool($value) => 'boolean', is_int($value) => 'integer', is_float($value) => 'decimal',
                    is_array($value) => 'json', default => 'string',
                };
            }
            if (! isset(RecordFields::TYPES[$type]) || $type === 'attachment') {
                throw new InvalidArgumentException("نوع فیلد «{$key}» برای ورود از فایل مجاز نیست.");
            }
            if (is_array($value) && $type === 'json') {
                $value = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            }
            try {
                $value = RecordFields::normalize($value, $type);
            } catch (InvalidArgumentException $exception) {
                throw new InvalidArgumentException("«{$key}»: ".$exception->getMessage());
            }
            if ($type === 'relation' && (! $project || ! ctype_digit((string) $value) || ! $project->activeRecords()->whereKey((int) $value)->exists())) {
                throw new InvalidArgumentException("رکورد مرتبط «{$key}» در پروژه یافت نشد.");
            }
            if ($parent === null && in_array($type, ['integer', 'decimal'], true) && $value !== null) {
                $numbers[$key][] = $value;
            }
            $positions[$index] = count($output['rows']);
            $output['rows'][] = compact('key', 'value', 'type', 'parent', 'depth');
        }
        foreach ($output['rows'] as $i => $field) {
            if ($field['type'] === 'formula') {
                try {
                    $output['rows'][$i]['result'] = (new RecordFormula)->evaluate((string) $field['value'], $numbers);
                } catch (InvalidArgumentException $exception) {
                    throw new InvalidArgumentException('«'.$field['key'].'»: '.$exception->getMessage());
                }
            }
        }
        foreach (['title' => 'عنوان', 'note' => 'یادداشت'] as $key => $label) {
            $value = $output[$key];
            if ($value !== null && (! is_string($value) || ($key === 'title' ? mb_strlen($value) > 255 : strlen($value) > 65535))) {
                throw new InvalidArgumentException("{$label} باید متن با طول مجاز باشد.");
            }
        }
        if (blank($output['title']) && blank($output['note']) && $output['rows'] === [] && ! $uuid) {
            throw new InvalidArgumentException('رکورد خالی است.');
        }

        return $output;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<mixed>
     */
    private function fields(array $row): array
    {
        if (array_key_exists('rows', $row)) {
            if (! is_array($row['rows']) || ! array_is_list($row['rows'])) {
                throw new InvalidArgumentException('فهرست فیلدها معتبر نیست.');
            }

            return $row['rows'];
        }
        $data = array_key_exists('data', $row) ? $row['data'] : array_diff_key($row, array_flip([
            'title', 'note', 'uuid', 'created_at', 'updated_at', '_project_uuid', '_project_name',
        ]));
        if (! is_array($data)) {
            throw new InvalidArgumentException('بخش data باید شامل کلید و مقدار باشد.');
        }
        $fields = [];
        $walk = function (array $data, ?int $parent = null) use (&$walk, &$fields): void {
            foreach ($data as $key => $value) {
                $key = (string) $key;
                $index = count($fields);
                if (is_array($value) && isset($value['__type'])) {
                    $fields[] = ['key' => $key, 'value' => $value['value'] ?? null, 'type' => $value['__type'], 'parent' => $parent];
                } elseif (is_array($value) && ! array_is_list($value)) {
                    $fields[] = ['key' => $key, 'value' => $value['value'] ?? null, 'parent' => $parent];
                    unset($value['value']);
                    $walk($value, $index);
                } else {
                    $fields[] = compact('key', 'parent', 'value');
                }
            }
        };
        $walk($data);

        return $fields;
    }
}
