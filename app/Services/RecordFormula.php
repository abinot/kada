<?php

namespace App\Services;

use InvalidArgumentException;

final class RecordFormula
{
    /** @var list<float|string> */
    private array $tokens = [];

    private int $position = 0;

    /**
     * Only literals and unambiguous numeric fields participate in arithmetic.
     *
     * @param  array<string, list<int|string|float>>  $fields
     */
    public function evaluate(string $expression, array $fields): string
    {
        $this->tokens = [];
        $this->position = 0;
        $expression = trim($expression);
        if (mb_strlen($expression) > 500) {
            throw new InvalidArgumentException('فرمول نباید بیشتر از ۵۰۰ نویسه باشد.');
        }

        $offset = 0;
        while ($offset < strlen($expression)) {
            if (count($this->tokens) >= 128 || ! preg_match('/\G\s*(\d+(?:\.\d+)?|[()+*\/-]|\{([^{}]+)\})/u', $expression, $match, 0, $offset)) {
                throw new InvalidArgumentException('فرمول معتبر نیست. فقط عدد، {کلید}، پرانتز و چهار عمل اصلی مجاز است.');
            }
            $offset += strlen($match[0]);
            if (isset($match[2])) {
                $key = trim($match[2]);
                if (count($fields[$key] ?? []) !== 1) {
                    throw new InvalidArgumentException("کلید «{$key}» باید یک مقدار عددی یکتا داشته باشد.");
                }
                $this->tokens[] = (float) $fields[$key][0];
            } else {
                $this->tokens[] = is_numeric($match[1]) ? (float) $match[1] : $match[1];
            }
        }

        $result = $this->expression();
        if (isset($this->tokens[$this->position]) || ! is_finite($result) || abs($result) >= 1e14) {
            throw new InvalidArgumentException('فرمول یا محدودهٔ نتیجه معتبر نیست.');
        }

        return number_format($result, 6, '.', '');
    }

    private function nextToken(): float|string|null
    {
        return $this->tokens[$this->position++] ?? null;
    }

    private function expression(int $minimum = 0): float
    {
        $token = $this->nextToken();
        if ($token === '(') {
            $left = $this->expression();
            if ($this->nextToken() !== ')') {
                throw new InvalidArgumentException('پرانتز فرمول بسته نشده است.');
            }
        } elseif ($token === '-' || $token === '+') {
            $left = ($token === '-' ? -1 : 1) * $this->expression(3);
        } elseif (is_float($token)) {
            $left = $token;
        } else {
            throw new InvalidArgumentException('در فرمول یک عدد یا کلید لازم است.');
        }

        while (isset($this->tokens[$this->position])) {
            $operator = $this->tokens[$this->position];
            $priority = match ($operator) {
                '+', '-' => 1,
                '*', '/' => 2,
                default => -1,
            };
            if ($priority < $minimum) {
                break;
            }
            $this->position++;
            $right = $this->expression($priority + 1);
            $left = match ($operator) {
                '+' => $left + $right,
                '-' => $left - $right,
                '*' => $left * $right,
                '/' => $right == 0 ? throw new InvalidArgumentException('تقسیم بر صفر مجاز نیست.') : $left / $right,
                default => throw new InvalidArgumentException('عملگر فرمول معتبر نیست.'),
            };
        }

        return $left;
    }
}
