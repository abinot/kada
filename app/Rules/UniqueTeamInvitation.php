<?php

namespace App\Rules;

use App\Models\Team;
use App\Models\TeamInvitation;
use App\Support\PhoneNumber;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

class UniqueTeamInvitation implements ValidationRule
{
    public function __construct(protected Team $team)
    {
        //
    }

    /**
     * Run the validation rule.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $phone = PhoneNumber::normalize(is_string($value) ? $value : null) ?? (string) $value;

        $isMember = $this->team->members()
            ->where('users.phone', $phone)
            ->exists();

        if ($isMember) {
            $fail('این کاربر از قبل عضو میزکار است.');

            return;
        }

        $hasPendingInvitation = TeamInvitation::where('team_id', $this->team->id)
            ->where('phone', $phone)
            ->whereNull('accepted_at')
            ->where(function ($query) {
                $query->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            })
            ->exists();

        if ($hasPendingInvitation) {
            $fail('برای این شماره قبلاً دعوت‌نامه فرستاده شده است.');
        }
    }
}
