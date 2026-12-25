<?php

use App\Models\Project;
use App\Models\Record;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->team = Team::factory()->create();
    $this->team->members()->attach($this->user->id, ['role' => 'owner']);
    $this->user->update(['current_team_id' => $this->team->id]);
    $this->user->refresh();

    $this->project = Project::create([
        'team_id' => $this->team->id,
        'name' => 'پروژه پس از ثبت',
    ]);

    $this->actingAs($this->user);
});

it('shows post-save options and defaults to going to the project record list', function () {
    $component = Livewire::test('pages::projects.records.create', ['project' => $this->project])
        ->set('title', 'رکورد اول')
        ->set('rows', [
            ['key' => 'name', 'value' => 'علی', 'type' => 'string'],
        ])
        ->call('save')
        ->assertSet('showPostSaveModal', true)
        ->assertSet('afterSave', 'list')
        ->assertHasNoErrors();

    $record = Record::query()->sole();

    expect($component->get('savedRecordId'))->toBe($record->id)
        ->and($record->getValue('name'))->toBe('علی');

    $component->call('continueAfterSave')
        ->assertRedirect(route('projects.records.index', [
            'current_team' => $this->team,
            'project' => $this->project,
        ]));

    expect(Record::query()->count())->toBe(1);
});

it('supports staying on the saved record or preparing an empty new record form', function () {
    $first = Livewire::test('pages::projects.records.create', ['project' => $this->project])
        ->set('title', 'رکورد ماندنی')
        ->set('note', 'یادداشت')
        ->set('rows', [['key' => 'name', 'value' => 'حسن', 'type' => 'string']])
        ->call('save')
        ->set('afterSave', 'stay')
        ->call('continueAfterSave');

    $saved = Record::query()->sole();

    $first->assertRedirect(route('projects.records.show', [
        'current_team' => $this->team,
        'project' => $this->project,
        'record' => $saved->uuid,
    ]));

    $second = Livewire::test('pages::projects.records.create', ['project' => $this->project])
        ->set('title', 'رکورد دوم')
        ->set('rows', [['key' => 'name', 'value' => 'رضا', 'type' => 'string']])
        ->call('save')
        ->set('afterSave', 'new')
        ->call('continueAfterSave')
        ->assertSet('showPostSaveModal', false)
        ->assertSet('savedRecordId', null)
        ->assertSet('title', '')
        ->assertSet('note', '')
        ->assertSet('afterSave', 'new');

    expect($second->get('rows'))->toHaveCount(1)
        ->and($second->get('rows')[0]['key'])->toBe('')
        ->and(Record::query()->count())->toBe(2);

    $second->set('title', 'رکورد سوم')
        ->call('save')
        ->assertSet('showPostSaveModal', true)
        ->assertSet('afterSave', 'list');

    expect(Record::query()->count())->toBe(3);
});

it('renders a live updating timestamp with unix time in the records table', function () {
    $record = Record::create(['title' => 'رکورد زمان']);
    $record->projects()->attach($this->project->id);

    Livewire::test('pages::projects.records.index', ['project' => $this->project])
        ->assertSeeHtml('x-text="label"')
        ->assertSeeHtml('setInterval')
        ->assertSeeHtml('ts: '.$record->fresh()->updated_at->timestamp)
        ->assertSeeHtml('datetime="'.$record->fresh()->updated_at->toIso8601String().'"');
});
