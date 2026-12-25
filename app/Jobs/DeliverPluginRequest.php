<?php

namespace App\Jobs;

use App\Core\Plugins\PluginRecordData;
use App\Models\Project;
use App\Models\Record;
use App\Models\RecordHistory;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Crypt;
use Plugins\Connector\ConnectorEndpoint;
use Plugins\Connector\Main;
use RuntimeException;

class DeliverPluginRequest implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 20;

    /** @var list<int> */
    public array $backoff = [15, 90];

    public function __construct(
        public readonly int $activationId,
        public readonly string $fingerprint,
        public readonly int $projectId,
        public readonly int $recordId,
        public readonly int $actorId,
        public readonly string $mode,
        public readonly ?int $historyId,
        public readonly string $deliveryId,
    ) {}

    public function handle(Main $connector, ConnectorEndpoint $endpoint, PluginRecordData $data): void
    {
        $actor = User::query()->find($this->actorId);
        $project = Project::query()->with('team')->find($this->projectId);
        $record = Record::withTrashed()->find($this->recordId);
        $history = $this->historyId ? RecordHistory::query()->find($this->historyId) : null;
        if (! $actor || ! $record || ! $project) {
            return;
        }
        $activation = $connector->activation($project, $record, $actor, $this->mode, $history);
        if (! $activation || $activation->id !== $this->activationId || $connector->fingerprint($activation) !== $this->fingerprint) {
            return;
        }

        $settings = $activation->settings;
        if ($this->mode === 'api') {
            $request = $endpoint->request($settings['api_url']);
            if (isset($settings['api_token'])) {
                $request->withToken(Crypt::decryptString($settings['api_token']));
            }
            $response = $request->get($settings['api_url'], ['record' => $record->uuid]);
        } else {
            $body = json_encode([
                'id' => $this->deliveryId,
                'event' => 'record.'.$history->action,
                'occurred_at' => $history->created_at?->toIso8601String(),
                'project' => $project->uuid,
                'record' => $record->uuid,
            ], JSON_THROW_ON_ERROR);
            $timestamp = (string) now()->timestamp;
            $signature = hash_hmac('sha256', $timestamp.'.'.$body, Crypt::decryptString($settings['secret']));
            $response = $endpoint->request($settings['webhook_url'])->withHeaders([
                'Idempotency-Key' => $this->deliveryId,
                'X-Kada-Timestamp' => $timestamp,
                'X-Kada-Signature' => 'sha256='.$signature,
            ])->withBody($body, 'application/json')->post($settings['webhook_url']);
        }

        if ($response->serverError() || in_array($response->status(), [408, 429], true)) {
            throw new RuntimeException('سرویس بیرونی موقتاً در دسترس نیست.');
        }
        if (! $response->successful()) {
            $this->fail(new RuntimeException('سرویس بیرونی درخواست را نپذیرفت: '.$response->status()));

            return;
        }
        if ($this->mode === 'api') {
            $result = $response->json($settings['response_key']);
            if (! is_scalar($result) || mb_strlen((string) $result) > 2000) {
                $this->fail(new RuntimeException('پاسخ سرویس بیرونی معتبر نیست.'));

                return;
            }
            $data->set($record, 'connector', 'api_result:'.$project->id, is_bool($result) ? ($result ? 'بله' : 'خیر') : (string) $result);
        }
    }
}
