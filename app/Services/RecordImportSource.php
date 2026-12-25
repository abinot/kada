<?php

namespace App\Services;

use Generator;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;
use JsonException;
use PDO;
use PDOException;

class RecordImportSource
{
    public function format(UploadedFile $file): string
    {
        return match (strtolower($file->getClientOriginalExtension())) {
            'json' => 'json',
            'ndjson', 'jsonl' => 'ndjson',
            'sqlite', 'sqlite3', 'db' => 'sqlite',
            'csv' => 'csv',
            default => throw new InvalidArgumentException('پسوند فایل پشتیبانی نمی‌شود.'),
        };
    }

    /**
     * Each key is the source row number. Invalid lines remain in the stream so
     * the preview can report all bad rows without buffering the whole upload.
     *
     * @return Generator<int, mixed>
     */
    public function rows(string $path, string $format): Generator
    {
        if ($format === 'sqlite') {
            yield from $this->sqlite($path);

            return;
        }
        $stream = fopen($path, 'rb');
        if (! $stream) {
            throw new InvalidArgumentException('فایل خوانده نشد.');
        }
        try {
            if (fread($stream, 3) !== "\xEF\xBB\xBF") {
                rewind($stream);
            }
            if ($format === 'json') {
                do {
                    $first = fgetc($stream);
                } while ($first !== false && str_contains(" \r\n\t", $first));
                if ($first === '[') {
                    yield from $this->jsonArray($stream);
                } else {
                    yield from $this->workspace($path);
                }

                return;
            }
            if ($format === 'csv') {
                yield from $this->csv($stream);

                return;
            }
            $number = 0;
            while (($line = fgets($stream)) !== false) {
                $number++;
                if (trim($line) === '') {
                    continue;
                }
                try {
                    yield $number => json_decode($line, true, 48, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
                } catch (JsonException) {
                    yield $number => new InvalidArgumentException('JSON این خط معتبر نیست.');
                }
            }
        } finally {
            fclose($stream);
        }
    }

    /**
     * Split only on delimiters outside strings and nested structures. The JSON
     * decoder validates each complete element before the import can be started.
     *
     * @param  resource  $stream
     */
    private function jsonArray(mixed $stream): Generator
    {
        $depth = $number = 0;
        $quoted = $escaped = $closed = false;
        $buffer = '';
        while (! feof($stream)) {
            $chunk = fread($stream, 65536);
            if ($chunk === false) {
                throw new InvalidArgumentException('فایل JSON خوانده نشد.');
            }
            $length = strlen($chunk);
            for ($i = 0; $i < $length; $i++) {
                $char = $chunk[$i];
                if ($closed) {
                    if (! str_contains(" \r\n\t", $char)) {
                        throw new InvalidArgumentException('پس از آرایهٔ JSON دادهٔ اضافه وجود دارد.');
                    }

                    continue;
                }
                if ($quoted) {
                    if ($escaped) {
                        $escaped = false;
                    } elseif ($char === '\\') {
                        $escaped = true;
                    } elseif ($char === '"') {
                        $quoted = false;
                    }
                } elseif ($depth === 0 && ($char === ',' || $char === ']')) {
                    $closed = $char === ']';
                    if ($closed && $number === 0 && trim($buffer) === '') {
                        continue;
                    }
                    $number++;
                    try {
                        yield $number => json_decode($buffer, true, 48, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
                    } catch (JsonException) {
                        yield $number => new InvalidArgumentException('ساختار JSON رکورد معتبر نیست.');
                    }
                    $buffer = '';

                    continue;
                } elseif ($char === '"') {
                    $quoted = true;
                } elseif ($char === '{' || $char === '[') {
                    $depth++;
                } elseif ($char === '}' || $char === ']') {
                    $depth--;
                }
                $buffer .= $char;
                if (strlen($buffer) > 8 * 1024 * 1024) {
                    throw new InvalidArgumentException('حجم یک رکورد JSON از ۸ مگابایت بیشتر است.');
                }
            }
        }
        if (! $closed) {
            throw new InvalidArgumentException('آرایهٔ JSON در رکورد '.($number + 1).' ناقص است.');
        }
    }

    private function workspace(string $path): Generator
    {
        if (filesize($path) > 8 * 1024 * 1024) {
            throw new InvalidArgumentException('برای خروجی میزکار بزرگ‌تر از ۸ مگابایت از NDJSON استفاده کن.');
        }
        $content = file_get_contents($path);
        if ($content === false) {
            throw new InvalidArgumentException('فایل JSON خوانده نشد.');
        }
        try {
            $data = json_decode(str_starts_with($content, "\xEF\xBB\xBF") ? substr($content, 3) : $content, true, 48, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            throw new InvalidArgumentException('فایل JSON معتبر نیست.');
        }
        if (! is_array($data)) {
            throw new InvalidArgumentException('ساختار JSON باید آرایه‌ای از رکوردها باشد.');
        }
        if (! is_array($data['projects'] ?? null)) {
            throw new InvalidArgumentException('ساختار JSON باید آرایه‌ای از رکوردها یا خروجی میزکار باشد.');
        }
        $number = 0;
        foreach ($data['projects'] as $project) {
            if (! is_array($project['records'] ?? null) || ! array_is_list($project['records'])) {
                throw new InvalidArgumentException('فهرست رکوردهای پروژه در خروجی میزکار معتبر نیست.');
            }
            foreach ($project['records'] as $row) {
                if (is_array($row)) {
                    $row['_project_uuid'] = $project['uuid'] ?? null;
                }
                yield ++$number => $row;
            }
        }
    }

    /** @param  resource  $stream */
    private function csv(mixed $stream): Generator
    {
        $headers = fgetcsv($stream, escape: '');
        if (! $headers || ! mb_check_encoding($headers, 'UTF-8') || count($headers) > 500) {
            throw new InvalidArgumentException('سرستون CSV با کدگذاری UTF-8 و حداکثر ۵۰۰ ستون لازم است.');
        }
        $headers = array_map(fn (?string $key): string => trim((string) $key), $headers);
        if (in_array('', $headers, true)) {
            throw new InvalidArgumentException('نام سرستون CSV نمی‌تواند خالی باشد.');
        }
        $number = 1;
        while (($cells = fgetcsv($stream, escape: '')) !== false) {
            $number++;
            if ($cells === [null]) {
                continue;
            }
            if (count($cells) !== count($headers) || ! mb_check_encoding($cells, 'UTF-8')) {
                yield $number => new InvalidArgumentException('تعداد ستون‌ها یا کدگذاری UTF-8 سطر معتبر نیست.');

                continue;
            }
            $row = ['rows' => []];
            foreach ($headers as $i => $key) {
                if (in_array($key, ['title', 'uuid', 'note'], true) && ! isset($row[$key])) {
                    $row[$key] = $cells[$i];
                } elseif (! in_array($key, ['created_at', 'updated_at'], true)) {
                    $row['rows'][] = ['key' => preg_replace('/^data\./', '', $key), 'value' => $cells[$i]];
                }
            }
            yield $number => $row;
        }
    }

    private function sqlite(string $path): Generator
    {
        if (file_get_contents($path, false, null, 0, 16) !== "SQLite format 3\0") {
            throw new InvalidArgumentException('فایل SQLite معتبر نیست.');
        }
        try {
            $pdo = new PDO('sqlite:'.$path);
            $pdo->exec('PRAGMA query_only = ON; PRAGMA trusted_schema = OFF');
            $table = $pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'records' AND sql NOT LIKE 'CREATE VIRTUAL%'");
            if (! $table || ! $table->fetchColumn()) {
                throw new InvalidArgumentException('جدول records در فایل SQLite یافت نشد.');
            }
            $number = 0;
            $rows = $pdo->query('SELECT * FROM records ORDER BY rowid', PDO::FETCH_ASSOC);
            if (! $rows) {
                throw new InvalidArgumentException('جدول records در فایل SQLite قابل خواندن نیست.');
            }
            foreach ($rows as $fields) {
                $number++;
                try {
                    $row = [
                        'uuid' => $fields['uuid'] ?? null, 'title' => $fields['title'] ?? null,
                        'note' => $fields['note'] ?? null, '_project_uuid' => $fields['project_uuid'] ?? null,
                        'data' => json_decode($fields['data_json'] ?? '{}', true, 48, JSON_THROW_ON_ERROR),
                    ];
                    if (isset($fields['fields_json'])) {
                        $row['rows'] = json_decode($fields['fields_json'], true, 48, JSON_THROW_ON_ERROR);
                    }
                    yield $number => $row;
                } catch (JsonException) {
                    yield $number => new InvalidArgumentException('دادهٔ JSON این رکورد در SQLite معتبر نیست.');
                }
            }
        } catch (PDOException) {
            throw new InvalidArgumentException('ساختار فایل SQLite قابل خواندن نیست.');
        }
    }
}
