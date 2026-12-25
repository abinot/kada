<?php

namespace App\Services;

use App\Mail\CenterNotification;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use RuntimeException;

class NotificationDelivery
{
    /**
     * @param  string|array{endpoint: string, keys: array{p256dh: string, auth: string}}  $destination
     */
    public function send(DatabaseNotification $notification, string $channel, string|array $destination): void
    {
        $title = $notification->data['title'];
        $body = $notification->data['body'];
        if ($channel === 'email') {
            Mail::to($destination)->send(new CenterNotification($title, $body));

            return;
        }

        $payload = match ($channel) {
            'sms' => ['to' => $destination, 'message' => $title."\n".$body],
            'push' => [
                'subscription' => $destination,
                'payload' => ['title' => $title, 'body' => $body, 'tag' => $notification->id],
            ],
            default => throw new InvalidArgumentException('Unknown notification channel.'),
        };

        $response = Http::acceptJson()->withToken(config("notification_center.{$channel}.token"))
            ->withHeaders(['Idempotency-Key' => $notification->id.':'.$channel])
            ->withoutRedirecting()->connectTimeout(3)->timeout(10)
            ->post(config("notification_center.{$channel}.url"), $payload);

        if (! $response->successful()) {
            throw new RuntimeException("Notification {$channel} gateway failed ({$response->status()}).", $response->status());
        }
    }
}
