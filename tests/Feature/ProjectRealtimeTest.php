<?php

use App\Models\Project;
use App\Models\Record;
use App\Models\RecordComment;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config([
        'operations.monitor.endpoint' => null,
        'operations.realtime' => [
            'enabled' => true, 'id' => '123', 'key' => 'example-key', 'secret' => 'test-only-secret',
            'host' => 'socket.example.test', 'port' => 443, 'scheme' => 'https', 'poll_seconds' => 17,
        ],
    ]);
});

it('authenticates the exact private project channel and rejects mismatched channels or socket ids', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner->currentTeam)->create();
    $params = ['current_team' => $owner->currentTeam, 'project' => $project];
    $channel = 'private-kada.project.'.$project->uuid;
    $url = route('projects.realtime.auth', $params);

    $this->getJson(route('projects.realtime', $params))->assertUnauthorized();
    $this->actingAs($owner)->getJson(route('projects.realtime', $params))
        ->assertJsonPath('socket.channel', $channel)->assertDontSee('test-only-secret');
    $this->postJson($url, ['socket_id' => '123.456', 'channel_name' => $channel])
        ->assertExactJson(['auth' => 'example-key:'.hash_hmac('sha256', '123.456:'.$channel, 'test-only-secret')]);
    $this->postJson($url, ['socket_id' => '123.456', 'channel_name' => $channel.'.other'])->assertForbidden();
    $this->postJson($url, ['socket_id' => '123.456:bad', 'channel_name' => $channel])->assertJsonValidationErrors('socket_id');
});

it('rejects both subscription and polling after project access is revoked', function () {
    $team = User::factory()->create()->currentTeam;
    $member = User::factory()->create();
    $team->members()->attach($member, ['role' => 'member', 'project_access' => ['default' => []]]);
    $project = Project::factory()->for($team)->create();
    $params = ['current_team' => $team, 'project' => $project];

    $this->actingAs($member)->getJson(route('projects.realtime', $params))->assertForbidden();
    $this->postJson(route('projects.realtime.auth', $params))->assertForbidden();
    $this->getJson(route('projects.realtime', ['current_team' => $member->currentTeam, 'project' => $project]))->assertNotFound();
});

it('coalesces committed changes across linked projects and sends only a signed invalidation', function () {
    Http::preventStrayRequests();
    Http::fake(['https://socket.example.test/apps/123/events*' => Http::response([])]);
    $owner = User::factory()->create();
    $projects = Project::factory()->for($owner->currentTeam)->count(2)->create();
    $other = Project::factory()->create();
    $url = route('projects.realtime', ['current_team' => $owner->currentTeam, 'project' => $projects[0]]);
    $this->actingAs($owner)->getJson($url)->assertJsonPath('revision', '0');

    DB::transaction(function () use ($projects) {
        $record = Record::factory()->create(['title' => 'private-name']);
        $record->projects()->attach($projects);
        $record->logHistory('updated', ['note' => 'private-content']);
    });
    $this->getJson($url);

    $this->assertDatabaseMissing('project_revisions', ['project_id' => $other->id]);
    expect($this->getJson($url)->json('revision'))->toBeUuid();
    Http::assertSentCount(1);
    Http::assertSent(function (Request $request) use ($projects): bool {
        $body = json_decode($request->body(), true);
        $query = parse_url($request->url(), PHP_URL_QUERY);
        [$signed, $signature] = explode('&auth_signature=', $query);
        $channels = $projects->map(fn (Project $project) => 'private-kada.project.'.$project->uuid)->all();
        sort($channels);
        sort($body['channels']);

        return $body === ['name' => 'kada.project.changed', 'channels' => $channels, 'data' => '{}']
            && $signature === hash_hmac('sha256', "POST\n/apps/123/events\n".$signed, 'test-only-secret');
    });
});

it('reconciles comments by polling with sockets disabled and ignores rolled-back writes', function () {
    Http::preventStrayRequests();
    config(['operations.realtime.enabled' => false]);
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner->currentTeam)->create();
    $record = Record::factory()->create();
    $record->projects()->attach($project);
    $url = route('projects.realtime', ['current_team' => $owner->currentTeam, 'project' => $project]);
    $this->actingAs($owner)->getJson($url)->assertJsonPath('socket', null)->assertJsonPath('poll', 17);
    $revision = $this->getJson($url)->json('revision');

    DB::beginTransaction();
    $record->logHistory('updated');
    DB::rollBack();
    $this->getJson($url);
    $this->getJson($url)->assertJsonPath('revision', $revision);
    RecordComment::create(['project_id' => $project->id, 'record_id' => $record->id, 'user_name' => 'author', 'body' => 'sensitive-comment']);
    $this->getJson($url);

    $response = $this->getJson($url)->assertDontSee('sensitive-comment');
    expect($response->json('revision'))->not->toBe($revision);
    Http::assertNothingSent();
});
