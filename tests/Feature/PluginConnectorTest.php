<?php

use App\Core\Plugins\PluginHooks;
use App\Core\Plugins\PluginManager;
use App\Core\Plugins\PluginRecordData;
use App\Enums\PluginScope;
use App\Jobs\DeliverPluginRequest;
use App\Models\Project;
use App\Models\Record;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Modules\Plugins\Livewire\PluginManagerPanel;
use Plugins\Connector\ConnectorEndpoint;
use Plugins\Connector\Livewire\ConnectorRecord;

beforeEach(function () {
    config(['kada.connector_allowed_hosts' => ['hooks.example.org']]);
    Http::preventStrayRequests();
    app()->instance(ConnectorEndpoint::class, new class extends ConnectorEndpoint
    {
        /** @var list<string> */
        public array $resolved = ['93.184.216.34'];

        protected function addresses(string $host): array
        {
            return $this->resolved;
        }
    });
});

/** @return array{User, Project, Record, PluginManager} */
function connectorWorkspace(): array
{
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner->currentTeam)->create();
    $record = Record::factory()->create(['title' => 'متن خصوصی', 'note' => 'یادداشت خصوصی']);
    $record->projects()->attach($project);
    $manager = app(PluginManager::class);
    $manager->sync();

    return [$owner, $project, $record, $manager];
}

it('queues signed metadata after history changes without exposing secrets or private values', function () {
    [$owner, $project, $record, $manager] = connectorWorkspace();
    $this->actingAs($owner);
    $url = 'https://hooks.example.org/kada';
    $secret = Str::random(48);
    $page = Livewire::test(PluginManagerPanel::class)->call('openSettings', 'connector')
        ->set('settings.project', $project->uuid)->set('settings.event', 'updated')
        ->set('settings.webhook_url', $url)->set('settings.secret', $secret)->call('saveSettings')
        ->assertHasNoErrors()->assertSet('editingSettingsSlug', null);
    $activation = $manager->activationFor('connector', PluginScope::Team, $project->team_id);
    expect($activation->settings['secret'])->not->toBe($secret);
    $page->call('openSettings', 'connector')->assertSet('settings.secret', '')->assertDontSee($secret)
        ->set('settings.webhook_url', 'https://hooks.example.org/other')->call('saveSettings')
        ->assertHasErrors('settings.secret');
    Queue::fake([DeliverPluginRequest::class]);
    Http::fake([$url => Http::response(null, 204)]);

    $record->logHistory('updated', ['note' => ['old' => 'محرمانه', 'new' => 'خصوصی']]);

    Queue::assertPushedOnce(DeliverPluginRequest::class);
    $job = Queue::pushed(DeliverPluginRequest::class)->sole();
    expect(serialize($job))->not->toContain($secret, $url, $record->title);
    app()->call([$job, 'handle']);
    Http::assertSent(function (Request $request) use ($url, $project, $record, $secret, $job): bool {
        $time = $request->header('X-Kada-Timestamp')[0];
        $signature = 'sha256='.hash_hmac('sha256', $time.'.'.$request->body(), $secret);
        $body = json_decode($request->body(), true, 32, JSON_THROW_ON_ERROR);

        return $request->method() === 'POST' && $request->url() === $url
            && $request->hasHeader('X-Kada-Signature', $signature) && $request->hasHeader('Idempotency-Key', $job->deliveryId)
            && array_keys($body) === ['id', 'event', 'occurred_at', 'project', 'record']
            && $body['event'] === 'record.updated' && $body['record'] === $record->uuid && $body['project'] === $project->uuid;
    });
});

it('only enqueues matching automation webhooks and cancels delivery after deactivation', function () {
    [$owner, $project, $record, $manager] = connectorWorkspace();
    $manager->activate('connector', PluginScope::Team, $project->team_id, [
        'project' => $project->uuid, 'webhook_url' => 'https://hooks.example.org/notify', 'secret' => Str::random(48),
    ], ['records.read', 'connector.send']);
    $manager->activate('automation', PluginScope::Team, $project->team_id, ['rules' => [[
        'name' => 'تغییر', 'project' => $project->uuid, 'event' => 'updated', 'action' => 'webhook',
    ]]], ['records.read', 'connector.send']);
    Queue::fake([DeliverPluginRequest::class]);

    $record->logHistory('updated', [], $owner);
    $record->logHistory('bulk_updated', [], $owner);
    $record->projects()->attach(Project::factory()->create());
    $record->logHistory('updated', [], $owner);
    Queue::assertPushedOnce(DeliverPluginRequest::class);
    $record->projects()->sync([$project->id]);
    $manager->deactivate('connector', PluginScope::Team, $project->team_id);
    app()->call([Queue::pushed(DeliverPluginRequest::class)->sole(), 'handle']);

    Http::assertNothingSent();
});

it('discards pending deliveries after the destination or actor access changes', function (string $change) {
    [$owner, $project, $record, $manager] = connectorWorkspace();
    $settings = ['project' => $project->uuid, 'event' => 'any', 'webhook_url' => 'https://hooks.example.org/old', 'secret' => Str::random(48)];
    $manager->activate('connector', PluginScope::Team, $project->team_id, $settings, ['records.read', 'connector.send']);
    Queue::fake([DeliverPluginRequest::class]);
    $record->logHistory('updated', [], $owner);
    $job = Queue::pushed(DeliverPluginRequest::class)->sole();
    match ($change) {
        'endpoint' => $manager->activate('connector', PluginScope::Team, $project->team_id,
            ['webhook_url' => 'https://hooks.example.org/new'] + $settings, ['records.read', 'connector.send']),
        'membership' => $project->team->members()->detach($owner),
        'permission' => $manager->activate('connector', PluginScope::Team, $project->team_id, $settings, ['records.read']),
    };

    app()->call([$job, 'handle']);

    Http::assertNothingSent();
})->with(['endpoint', 'membership', 'permission']);

it('fetches only the selected response value for an authorized record and isolates it from core data', function () {
    [$owner, $project, $record, $manager] = connectorWorkspace();
    $this->actingAs($owner);
    $token = Str::random(40);
    $url = 'https://hooks.example.org/lookup';
    $activation = $manager->activate('connector', PluginScope::Team, $project->team_id, [
        'project' => $project->uuid, 'api_url' => $url, 'api_token' => $token, 'response_key' => 'data.status',
    ], ['records.read', 'connector.fetch']);
    Http::fake([$url.'?record='.$record->uuid => Http::response(['data' => ['status' => 'آماده', 'secret' => 'پنهان']])]);
    $route = route('connector.record', ['current_team' => $project->team, 'project' => $project, 'record' => $record]);
    $this->get($route)->assertSee('دریافت داده');
    expect(app(PluginHooks::class)->render('record.show', compact('project', 'record')))->toContain($route);

    $page = Livewire::test(ConnectorRecord::class, compact('project', 'record'))->call('fetch')->assertSee('آماده')->assertDontSee('پنهان');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET' && $request->hasHeader('Authorization', 'Bearer '.$token));
    expect(app(PluginRecordData::class)->all($record, 'connector'))->toBe(['api_result:'.$project->id => 'آماده']);
    expect($record->values()->count())->toBe(0);
    $activation->update(['permissions' => ['records.read']]);
    $page->call('fetch')->assertForbidden();
});

it('does not allow unauthorized webhook destinations', function (string $url) {
    [$owner, $project, $record, $manager] = connectorWorkspace();

    expect(fn () => $manager->activate('connector', PluginScope::Team, $project->team_id, [
        'project' => $project->uuid, 'webhook_url' => $url, 'secret' => Str::random(40),
    ], ['records.read', 'connector.send']))->toThrow(ValidationException::class);
    expect($manager->activationFor('connector', PluginScope::Team, $project->team_id))->toBeNull();
})->with([
    'unencrypted' => 'http://hooks.example.org',
    'different host' => 'https://other.example.org',
    'nonstandard port' => 'https://hooks.example.org:8443',
    'embedded credentials' => 'https://user@hooks.example.org/',
    'query' => 'https://hooks.example.org/?token=value',
]);

it('rejects a nonpublic DNS result even if another address is public', function () {
    $endpoint = app(ConnectorEndpoint::class);
    $endpoint->resolved[] = '10.0.0.1';

    expect(fn () => $endpoint->request('https://hooks.example.org/kada'))->toThrow(RuntimeException::class, 'مقصد اتصال عمومی نیست.');
    Http::assertNothingSent();
});
