<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\NotificationCenter;
use App\Services\NotificationDelivery;
use App\Services\NotificationPreferences;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Throwable;

class DeliverNotification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public int $timeout = 45;

    public function __construct(public string $notificationId, public string $channel) {}

    public function handle(NotificationCenter $center, NotificationPreferences $preferences, NotificationDelivery $delivery): void
    {
        $claim = DB::transaction(function () use ($center): ?array {
            $notification = DatabaseNotification::query()->where('type', NotificationCenter::TYPE)
                ->where('notifiable_type', (new User)->getMorphClass())->lockForUpdate()->find($this->notificationId);

            if (($notification?->data['channels'][$this->channel] ?? null) !== 'queued') {
                return null;
            }

            $user = $notification->notifiable;
            if (! $user instanceof User || ! $center->visibleTo($user, $notification->id)->exists()) {
                $this->setStatus($notification, 'skipped');

                return null;
            }

            $this->setStatus($notification, 'sending');

            return [$notification, $user];
        });

        if (! $claim) {
            return;
        }

        [$notification, $user] = $claim;
        try {
            $destination = $preferences->destinations($user)[$this->channel] ?? null;
            if (! $destination) {
                $this->finish('skipped');

                return;
            }

            $delivery->send($notification, $this->channel, $destination);
        } catch (Throwable $exception) {
            // SMTP has no idempotency contract. Only the HTTP gateways can safely retry.
            $retryable = $exception instanceof ConnectionException || $exception->getCode() === 429
                || ($exception->getCode() >= 500 && $exception->getCode() < 600);
            if ($this->channel === 'email' || ! $retryable || $this->attempts() >= $this->tries) {
                $this->finish('failed');
                $this->fail($exception);

                return;
            }

            $this->finish('queued');
            throw $exception;
        }

        $this->finish('sent');
    }

    public function failed(?Throwable $exception): void
    {
        $this->finish('failed');
    }

    private function finish(string $status): void
    {
        DB::transaction(function () use ($status): void {
            $notification = DatabaseNotification::query()->lockForUpdate()->find($this->notificationId);
            if (($notification?->data['channels'][$this->channel] ?? null) === 'sending') {
                $this->setStatus($notification, $status);
            }
        });
    }

    private function setStatus(DatabaseNotification $notification, string $status): void
    {
        $data = $notification->data;
        $data['channels'][$this->channel] = $status;
        $notification->update(['data' => $data]);
    }
}
