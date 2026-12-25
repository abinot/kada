<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** @phpstan-type PushSubscription array{endpoint: string, keys: array{p256dh: string, auth: string}} */
class NotificationPreferences
{
    /**
     * @return array{timezone: string, email: ?string, sms: bool, push: ?PushSubscription}
     */
    public function for(User $user): array
    {
        $saved = $user->notification_preferences
            ? json_decode(Crypt::decryptString($user->notification_preferences), true, flags: JSON_THROW_ON_ERROR)
            : [];

        return [
            'timezone' => $saved['timezone'] ?? config('notification_center.timezone'),
            'email' => $saved['email'] ?? null,
            'sms' => $saved['sms'] ?? false,
            'push' => $saved['push'] ?? null,
        ];
    }

    /**
     * @param  array{timezone?: string, email?: ?string, sms?: bool, push?: ?PushSubscription}  $changes
     */
    public function update(User $user, array $changes): void
    {
        DB::transaction(function () use ($user, $changes): void {
            $current = User::query()->lockForUpdate()->findOrFail($user->id);
            $preferences = array_replace($this->for($current), $changes);
            $current->notification_preferences = Crypt::encryptString(json_encode($preferences, JSON_THROW_ON_ERROR));
            $current->save();
            $user->notification_preferences = $current->notification_preferences;
        });
    }

    public function configured(string $channel): bool
    {
        if ($channel === 'email') {
            return config('notification_center.email.enabled') && ! in_array(config('mail.default'), ['log', 'array'], true);
        }

        return in_array($channel, ['sms', 'push'], true)
            && str_starts_with((string) config("notification_center.{$channel}.url"), 'https://')
            && filled(config("notification_center.{$channel}.token"))
            && ($channel !== 'push' || filled(config('notification_center.push.public_key')));
    }

    /**
     * @return array<string, string|PushSubscription>
     */
    public function destinations(User $user): array
    {
        $preferences = $this->for($user);

        return array_filter([
            'email' => $preferences['email'],
            'sms' => $preferences['sms'] ? $user->phone : null,
            'push' => $preferences['push'],
        ], fn (mixed $value, string $channel): bool => filled($value) && $this->configured($channel), ARRAY_FILTER_USE_BOTH);
    }
}
