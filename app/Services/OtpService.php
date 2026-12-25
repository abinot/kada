<?php

namespace App\Services;

use App\Models\OtpChallenge;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class OtpService
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array{OtpChallenge, string}
     */
    public function send(string $phone, string $purpose, ?string $name = null, array $payload = []): array
    {
        $phone = PhoneNumber::normalize($phone) ?? $phone;
        $length = (int) config('kada.otp.length', 6);
        $min = $length > 1 ? 10 ** ($length - 1) : 0;
        $max = (10 ** $length) - 1;
        $code = (string) random_int($min, $max);

        OtpChallenge::query()
            ->where('phone', $phone)
            ->where('purpose', $purpose)
            ->whereNull('consumed_at')
            ->update(['consumed_at' => now()]);

        $challenge = OtpChallenge::create([
            'phone' => $phone,
            'purpose' => $purpose,
            'code_hash' => Hash::make($code),
            'name' => $name,
            'payload' => $payload ?: null,
            'expires_at' => now()->addMinutes((int) config('kada.otp.expires_minutes', 3)),
        ]);

        return [$challenge, $code];
    }

    public function verify(OtpChallenge $challenge, string $code, ?string $phone = null, ?string $purpose = null): bool
    {
        if ($phone !== null && $challenge->phone !== PhoneNumber::normalize($phone)) {
            return false;
        }

        if ($purpose !== null && $challenge->purpose !== $purpose) {
            return false;
        }

        if ($challenge->consumed_at !== null) {
            throw ValidationException::withMessages([
                'code' => ['این کد قبلاً استفاده شده است. دوباره درخواست کد کنید.'],
            ]);
        }

        if ($challenge->expires_at && $challenge->expires_at->isPast()) {
            throw ValidationException::withMessages([
                'code' => ['کد تأیید منقضی شده است. دوباره درخواست کد کنید.'],
            ]);
        }

        if ($challenge->attempts >= (int) config('kada.otp.max_attempts', 5)) {
            throw ValidationException::withMessages([
                'code' => ['تعداد تلاش‌ها بیش از حد مجاز است. دوباره درخواست کد کنید.'],
            ]);
        }

        $code = PhoneNumber::normalizeDigits($code);

        if (! Hash::check($code, $challenge->code_hash)) {
            $challenge->increment('attempts');

            return false;
        }

        $challenge->update(['consumed_at' => now()]);

        return true;
    }

    public function exposedCode(?string $code): ?string
    {
        if (! config('kada.otp.expose_code')) {
            return null;
        }

        return $code;
    }
}
