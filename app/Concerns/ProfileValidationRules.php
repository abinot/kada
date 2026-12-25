<?php

namespace App\Concerns;

use App\Models\User;
use App\Support\PhoneNumber;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

trait ProfileValidationRules
{
    /**
     * @return array<string, array<int, ValidationRule|array<mixed>|string>>
     */
    protected function profileRules(?int $userId = null): array
    {
        return [
            'name' => $this->nameRules(),
            'phone' => $this->phoneRules($userId),
        ];
    }

    /**
     * @return array<int, ValidationRule|array<mixed>|string>
     */
    protected function nameRules(): array
    {
        return ['required', 'string', 'max:255'];
    }

    /**
     * @return array<int, ValidationRule|array<mixed>|string>
     */
    protected function phoneRules(?int $userId = null): array
    {
        $unique = Rule::unique(User::class, 'phone');

        if ($userId !== null) {
            $unique->ignore($userId);
        }

        return [
            'required',
            'string',
            function (string $attribute, mixed $value, \Closure $fail): void {
                if (! PhoneNumber::isValid(is_string($value) ? $value : null)) {
                    $fail('شماره موبایل معتبر وارد کنید.');
                }
            },
            $unique,
        ];
    }
}
