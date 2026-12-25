<?php

namespace Plugins\Framework;

use DateTimeInterface;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class FrameworkWorkflow
{
    public const OPERATORS = [
        'equals' => 'برابر است با',
        'not_equals' => 'برابر نیست با',
        'filled' => 'پر است',
        'empty' => 'خالی است',
    ];

    /** @return array{statuses: list<string>, initial: ?string, transitions: array<string, list<string>>} */
    public static function normalize(mixed $workflow): array
    {
        if (! is_array($workflow) || ! is_array($workflow['statuses'] ?? []) || ! is_array($workflow['transitions'] ?? [])) {
            throw new InvalidArgumentException('تعریف گردش کار معتبر نیست.');
        }

        $statuses = [];
        foreach ($workflow['statuses'] ?? [] as $status) {
            if (! is_string($status) || trim($status) === '' || mb_strlen($status) > 80 || in_array(trim($status), $statuses, true)) {
                throw new InvalidArgumentException('نام هر وضعیت باید یکتا و بین ۱ تا ۸۰ نویسه باشد.');
            }
            $statuses[] = trim($status);
        }

        $initial = $workflow['initial'] ?? $statuses[0] ?? null;
        if ($initial !== null && ! in_array($initial, $statuses, true)) {
            throw new InvalidArgumentException('وضعیت آغازین در فهرست وضعیت‌ها نیست.');
        }

        $transitions = [];
        foreach ($workflow['transitions'] ?? [] as $from => $targets) {
            if (! in_array((string) $from, $statuses, true) || ! is_array($targets)) {
                throw new InvalidArgumentException('مبدأ تغییر وضعیت معتبر نیست.');
            }

            foreach ($targets as $target) {
                if (! in_array($target, $statuses, true) || $target === (string) $from) {
                    throw new InvalidArgumentException("مقصد تغییر وضعیت از «{$from}» معتبر نیست.");
                }
            }

            $transitions[$from] = array_values(array_unique($targets));
        }

        return compact('statuses', 'initial', 'transitions');
    }

    /**
     * @param  array<string, mixed>  $workflow
     * @return list<string>
     */
    public static function options(array $workflow, ?string $current): array
    {
        if ($current === null) {
            return $workflow['initial'] === null ? [] : [$workflow['initial']];
        }

        return [$current, ...array_values($workflow['transitions'][$current] ?? [])];
    }

    /** @return array<string, array{old: ?string, new: ?string}> */
    public static function statusChange(?string $previous, ?string $status): array
    {
        return $status === $previous ? [] : ['تغییر وضعیت' => ['old' => $previous, 'new' => $status]];
    }

    /** @param  array<string, mixed>  $workflow */
    public static function resolve(array $workflow, ?string $current, ?string $requested): ?string
    {
        $status = $requested ?? $current ?? $workflow['initial'];
        if ($status === null || (in_array($status, $workflow['statuses'], true) && in_array($status, self::options($workflow, $current), true))) {
            return $status;
        }

        throw ValidationException::withMessages(['__status' => 'تغییر به این وضعیت در گردش کار مجاز نیست.']);
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     * @param  list<string>  $statuses
     * @return list<array<string, mixed>>
     */
    public static function normalizeConditions(array $fields, array $statuses): array
    {
        $sources = array_column($fields, 'type', 'key');
        if ($statuses !== []) {
            $sources['__status'] = 'string';
        }

        $dependencies = [];
        foreach ($fields as $index => $field) {
            foreach (['visible_if', 'required_if'] as $rule) {
                $condition = $field[$rule];
                if ($condition === null) {
                    continue;
                }

                $source = $condition['field'] ?? null;
                $operator = $condition['operator'] ?? 'equals';
                if (! is_array($condition) || ! is_string($source) || ! isset($sources[$source]) || $source === $field['key']
                    || ! is_string($operator) || ! isset(self::OPERATORS[$operator])) {
                    throw new InvalidArgumentException("شرط فیلد «{$field['label']}» معتبر نیست.");
                }

                $value = null;
                if (in_array($operator, ['equals', 'not_equals'], true)) {
                    $value = self::comparable($condition['value'] ?? null, $sources[$source]);
                    if ($value === null || ($source === '__status' && ! in_array($value, $statuses, true))) {
                        throw new InvalidArgumentException("مقدار شرط فیلد «{$field['label']}» معتبر نیست.");
                    }
                }

                $fields[$index][$rule] = ['field' => $source, 'operator' => $operator, 'value' => $value];
                if ($rule === 'visible_if') {
                    $dependencies[$field['key']] = $source;
                }
            }
        }

        foreach (array_keys($dependencies) as $key) {
            $seen = [];
            while (isset($dependencies[$key])) {
                if (isset($seen[$key])) {
                    throw new InvalidArgumentException('شرط‌های نمایش فیلدها نباید به‌صورت حلقه‌ای به هم وابسته باشند.');
                }
                $seen[$key] = true;
                $key = $dependencies[$key];
            }
        }

        return $fields;
    }

    /**
     * A hidden field cannot control another field, even when a client sends a stale value.
     *
     * @param  array<string, mixed>  $definition
     * @param  array<string, mixed>  $values
     * @return array<string, array<string, mixed>>
     */
    public static function visibleFields(array $definition, array $values, ?string $status): array
    {
        $fields = array_column($definition['fields'], null, 'key');
        $values['__status'] = $status;

        $matches = function (?array $condition) use ($fields, $values, &$matches): bool {
            if ($condition === null) {
                return true;
            }

            $source = $condition['field'];
            if (! $matches($fields[$source]['visible_if'] ?? null)) {
                return false;
            }

            $actual = self::comparable($values[$source] ?? null, $fields[$source]['type'] ?? 'string');

            return match ($condition['operator']) {
                'equals' => $actual === $condition['value'],
                'not_equals' => $actual !== $condition['value'],
                'empty' => $actual === null,
                'filled' => $actual !== null,
                default => throw new InvalidArgumentException('عملگر شرط معتبر نیست.'),
            };
        };

        $visible = [];
        foreach ($fields as $key => $field) {
            if ($matches($field['visible_if'])) {
                $field['required'] = $field['required'] || ($field['required_if'] !== null && $matches($field['required_if']));
                $visible[$key] = $field;
            }
        }

        return $visible;
    }

    private static function comparable(mixed $value, string $type): ?string
    {
        if ($type === 'json' && is_array($value)) {
            return $value === [] ? null : json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format($type === 'date' ? 'Y-m-d' : 'Y-m-d H:i:s');
        }

        if (! is_scalar($value) || (is_string($value) && trim($value) === '')) {
            return null;
        }

        if ($type === 'boolean') {
            return match (filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)) {
                true => '1',
                false => '0',
                default => null,
            };
        }

        if (in_array($type, ['integer', 'decimal'], true)) {
            return is_numeric($value) ? (string) ($value + 0) : null;
        }

        if ($type === 'datetime') {
            $value = str_replace('T', ' ', (string) $value);

            return strlen($value) === 16 ? $value.':00' : $value;
        }

        return trim((string) $value);
    }
}
