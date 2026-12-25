<?php

namespace App\Core\Plugins;

use App\Models\Record;

final class PluginFields
{
    public static function value(Record $record, string $field): mixed
    {
        return match ($field) {
            'title' => $record->title,
            'note' => $record->note,
            'created_at' => $record->created_at?->toDateString(),
            default => $record->rootValueAt(self::key($field))?->typedValue(),
        };
    }

    public static function key(string $field): string
    {
        return str_starts_with($field, 'data.') ? substr($field, 5) : $field;
    }

    public static function matches(mixed $value, string $operator, string $expected): bool
    {
        $text = is_bool($value) ? ($value ? '1' : '0') : (string) $value;

        return match ($operator) {
            'equals' => $text === $expected,
            'not_equals' => $text !== $expected,
            'contains' => $expected !== '' && mb_stripos($text, $expected) !== false,
            'gt' => is_numeric($text) && is_numeric($expected) && $text > $expected,
            'lt' => is_numeric($text) && is_numeric($expected) && $text < $expected,
            'empty' => $text === '',
            'always' => true,
            default => false,
        };
    }
}
