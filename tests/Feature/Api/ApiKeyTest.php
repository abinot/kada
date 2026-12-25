<?php

use App\Core\Plugins\PluginManager;
use App\Enums\PluginScope;
use App\Models\ApiKey;
use App\Models\Record;
use App\Models\Team;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->team = $this->user->personalTeam();
    $this->office = $this->team->projects()->create(['name' => 'دفتر']);
    $this->other = $this->team->projects()->create(['name' => 'مدیریت']);
    $this->endpoint = route('api.v1.projects.records.index', $this->office);
    $this->all = ['all' => true, 'teams' => [], 'projects' => []];
    $this->selected = ['all' => false, 'teams' => [], 'projects' => [$this->office->id]];
});

it('issues multiple scoped keys from settings, showing the secret once and only revoking owned keys', function () {
    $outside = User::factory()->create();
    $foreignKey = ApiKey::factory()->for($outside)->create();
    $this->actingAs($this->user)->get(route('api-keys.index'))->assertOk()->assertSee('کل حساب کاربری')->assertSee('دفتر');
    $settings = Livewire::test('pages::settings.api-keys')
        ->set('name', 'گزارش‌گیر')->call('issue')->assertHasErrors('scope')
        ->set('teamIds', [$outside->personalTeam()->id])->call('issue')->assertHasErrors('teamIds.0')
        ->set('teamIds', [])->set('projectIds', [(string) $this->office->id])->set('readOnly', true)
        ->set('expires', now()->addDays(2)->toDateString())
        ->call('issue')->assertHasNoErrors()->assertDispatched('api-key-issued', function (string $event, array $params): bool {
            $key = $this->user->apiKeys()->sole();

            return $key->token_hash === hash('sha256', $params['token']) && ! str_contains($key->toJson(), $params['token']);
        });
    $first = $this->user->apiKeys()->sole();
    expect($first->scope)->toEqual($this->selected)->and($first->read_only)->toBeTrue();
    $settings->set('name', 'اتصال دوم')->set('all', true)->call('issue')->assertHasNoErrors()->assertSee('گزارش‌گیر')
        ->call('revoke', $first->id)->assertDontSee('گزارش‌گیر');
    expect($first->refresh()->revoked_at)->not->toBeNull()->and($this->user->apiKeys()->whereNull('revoked_at')->sole()->scope)->toEqual($this->all);
    $settings->call('revoke', $foreignKey->id)->assertNotFound();
    expect($foreignKey->refresh()->revoked_at)->toBeNull();
});

it('requires an unexpired and unrevoked bearer even if the browser is signed in', function () {
    $this->actingAs($this->user)->getJson('/api/v1/workspaces')->assertUnauthorized();
    $expired = ApiKey::issue($this->user, 'قدیمی', $this->all, false, now()->subDay());
    $this->withToken($expired)->getJson('/api/v1/workspaces')->assertUnauthorized();
    $token = ApiKey::issue($this->user, 'فعال', $this->all);
    $this->withToken($token)->getJson('/api/v1/workspaces')->assertOk()->assertJsonCount(2, 'data.0.projects');
    $this->user->apiKeys()->update(['revoked_at' => now()]);
    $this->getJson('/api/v1/workspaces')->assertUnauthorized();
});

it('selects account, entire workspace including future projects, or just the selected project', function () {
    $extra = Team::factory()->create();
    $extra->members()->attach($this->user, ['role' => 'member']);
    $external = $extra->projects()->create(['name' => 'پروژه دیگر']);
    $projectToken = ApiKey::issue($this->user, 'دفتر', $this->selected);
    $teamToken = ApiKey::issue($this->user, 'همه در میزکار', ['all' => false, 'teams' => [$this->team->id], 'projects' => []]);
    $future = $this->team->projects()->create(['name' => 'پروژه جدید']);
    $this->withToken($projectToken)->getJson('/api/v1/workspaces')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonCount(1, 'data.0.projects')->assertJsonPath('data.0.projects.0.records_url', $this->endpoint);
    $this->getJson(route('api.v1.projects.records.index', $this->other))->assertNotFound();
    $this->withToken($teamToken)->getJson('/api/v1/workspaces')->assertJsonCount(3, 'data.0.projects');
    $this->getJson(route('api.v1.projects.records.index', $future))->assertOk();
    $this->getJson(route('api.v1.projects.records.index', $external))->assertNotFound();
    $this->withToken(ApiKey::issue($this->user, 'همه', $this->all))->getJson('/api/v1/workspaces')->assertJsonCount(2, 'data');
    $this->getJson(route('api.v1.projects.records.index', $external))->assertOk();
    $extra->members()->detach($this->user);
    $this->getJson(route('api.v1.projects.records.index', $external))->assertNotFound();
});

it('validates typed rows transactionally, preserves duplicate keys and keeps plugin rows private', function () {
    $this->withToken(ApiKey::issue($this->user, 'ثبت', $this->selected));
    $this->postJson($this->endpoint, ['rows' => [['key' => 'تاریخ', 'type' => 'date', 'value' => '2026-02-31']]])
        ->assertUnprocessable()->assertJsonValidationErrors('rows.0.value');
    expect(Record::count())->toBe(0);
    $response = $this->postJson($this->endpoint, ['title' => 'فاکتور', 'rows' => [
        ['key' => 'شماره', 'type' => 'integer', 'value' => 12], ['key' => 'شماره', 'type' => 'integer', 'value' => 24],
    ]])->assertCreated()->assertJsonPath('data.rows.1.value', 24);
    $record = Record::sole();
    $record->pluginValues('reminder')->create(['plugin_slug' => 'reminder', 'key' => 'message', 'value_string' => 'یادآور']);
    $url = $this->endpoint.'/'.$response->json('data.uuid');
    $this->getJson($url)->assertOk()->assertJsonCount(2, 'data.rows')->assertDontSee('reminder');
    $this->getJson($this->endpoint.'?per_page=1')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.rows.0.value', 12);
    $this->patchJson($url, ['note' => 'اصلاح'])->assertOk()->assertJsonPath('data.note', 'اصلاح')->assertJsonCount(2, 'data.rows');
    $this->patchJson($url, ['rows' => []])->assertOk()->assertJsonCount(0, 'data.rows');
    expect($record->pluginValues('reminder')->count())->toBe(1)->and($record->created_by)->toBe($this->user->id);
    $this->deleteJson($url)->assertNoContent();
    $this->getJson($url)->assertNotFound();
});

it('returns the final record after committed automation to API callers', function () {
    $manager = app(PluginManager::class);
    $manager->setup();
    $manager->activate('automation', PluginScope::Team, $this->team->id, ['rules' => [
        ['name' => 'ثبت', 'project' => $this->office->uuid, 'event' => 'created', 'action' => 'set_title', 'value' => 'ثبت قطعی'],
        ['name' => 'تغییر', 'project' => $this->office->uuid, 'event' => 'updated', 'action' => 'set_note', 'value' => 'بازبینی شود'],
    ]], ['records.read', 'records.update']);

    $this->withToken(ApiKey::issue($this->user, 'خودکارسازی', $this->selected));
    $uuid = $this->postJson($this->endpoint, ['title' => 'پیش‌نویس'])
        ->assertCreated()->assertJsonPath('data.title', 'ثبت قطعی')->json('data.uuid');
    $this->patchJson($this->endpoint.'/'.$uuid, ['title' => 'اصلاح‌شده'])
        ->assertOk()->assertJsonPath('data.note', 'بازبینی شود');
    expect(Record::sole()->histories()->where('action', 'automation_applied')->count())->toBe(2);
});

it('enforces read only keys, record membership, link boundaries and live permission changes', function () {
    $record = Record::create(['title' => 'مشترک', 'created_by' => $this->user->id]);
    $record->projects()->attach($this->other);
    $url = $this->endpoint.'/'.$record->uuid;
    $this->withToken(ApiKey::issue($this->user, 'خواندن', $this->all, true))->postJson($this->endpoint, ['title' => 'محدود'])->assertForbidden();
    $this->getJson($url)->assertNotFound();
    $record->projects()->attach($this->office);
    $this->withToken(ApiKey::issue($this->user, 'دفتر', $this->selected))->getJson($url)->assertOk();
    $this->patchJson($url, ['title' => 'تغییر'])->assertForbidden();
    $this->deleteJson($url)->assertForbidden();
    $member = User::factory()->create();
    $this->team->members()->attach($member, ['role' => 'member']);
    $this->withToken(ApiKey::issue($member, 'عضو', $this->all))->patchJson($url, ['title' => 'اصلاح'])->assertOk();
    $this->office->update(['protect_manager_records' => true]);
    $this->patchJson($url, ['title' => 'تغییر'])->assertForbidden();
    $membership = $member->teamMemberships()->where('team_id', $this->team->id)->sole();
    $membership->project_access = ['default' => ['view'], 'projects' => [$this->other->id => []]];
    $membership->save();
    $this->postJson($this->endpoint, ['title' => 'محدود'])->assertForbidden();
    $this->getJson(route('api.v1.projects.records.index', $this->other))->assertNotFound();
    expect($record->refresh()->title)->toBe('اصلاح');
});
