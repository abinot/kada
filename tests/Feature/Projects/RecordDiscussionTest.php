<?php

use App\Models\Project;
use App\Models\Record;
use App\Models\RecordComment;
use App\Models\User;
use Livewire\Livewire;

it('combines project comments and record changes, escapes text and notifies each mentioned member only once', function () {
    $this->travelTo('2026-12-01 09:00:00');
    $author = User::factory()->create();
    $this->actingAs($author);
    $project = Project::factory()->for($author->currentTeam)->create();
    $record = Record::factory()->hasAttached($project)->create(['title' => 'درخواست']);
    $member = User::factory()->create(['name' => 'نیلوفر احمدی']);
    $other = User::factory()->create(['name' => 'نیلوفر']);
    $author->currentTeam->members()->attach([$member->id, $other->id], ['role' => 'member']);
    $record->logHistory('updated', ['title' => ['old' => 'نام قبلی', 'new' => 'درخواست']]);
    $this->travel(2)->minutes();

    Livewire::test('record-discussion', compact('project', 'record'))
        ->set('body', '@نیلوفر احمدی، لطفاً <b>بررسی</b> کن.')
        ->set('mentionIds', [$member->uuid])
        ->call('addComment')->assertHasNoErrors()->assertSet('body', '')->assertSet('mentionIds', [])
        ->assertSee('&lt;b&gt;بررسی&lt;/b&gt;', false)->assertDontSee('<b>بررسی</b>', false);
    Livewire::test('record-discussion', compact('project', 'record'))
        ->assertSeeInOrder(['لطفاً', 'نام قبلی', 'ایجاد رکورد']);

    $comment = RecordComment::query()->sole();
    expect($comment->user_id)->toBe($author->id)
        ->and($comment->mentions)->toBe([['uuid' => $member->uuid, 'name' => $member->name]]);
    $this->assertDatabaseCount('notifications', 1);
    $this->assertDatabaseHas('notifications', ['notifiable_id' => $member->id, 'record_id' => $record->id, 'project_id' => $project->id]);

    $this->actingAs($member);
    Livewire::test('record-discussion', compact('project', 'record'))
        ->set('body', '@نیلوفر، گزارش را دیدی؟')->call('addComment')->assertHasNoErrors();
    $this->assertDatabaseHas('notifications', ['notifiable_id' => $other->id, 'record_id' => $record->id]);
});

it('never saves blank comments or mentions outside the permitted project membership', function () {
    $owner = User::factory()->create();
    $this->actingAs($owner);
    $project = Project::factory()->for($owner->currentTeam)->create();
    $record = Record::factory()->hasAttached($project)->create();
    $outsider = User::factory()->create();
    $restricted = User::factory()->create();
    $owner->currentTeam->members()->attach($restricted, ['role' => 'member', 'project_access' => ['default' => []]]);

    Livewire::test('record-discussion', compact('project', 'record'))
        ->assertDontSee('@'.$restricted->name)->assertDontSee($restricted->uuid)
        ->set('body', '   ')->call('addComment')->assertHasErrors('body')->assertSee('متن دیدگاه را بنویسید.')
        ->set('body', 'پیگیری کن')->set('mentionIds', [$outsider->uuid])->call('addComment')->assertHasErrors('mentionIds')
        ->set('mentionIds', [$restricted->uuid])->call('addComment')->assertHasErrors('mentionIds');

    $this->assertDatabaseCount('record_comments', 0);
    $this->assertDatabaseCount('notifications', 0);
});

it('keeps comments private to the project even when the record is shared and checks the active link on each request', function () {
    $comment = RecordComment::factory()->create(['body' => 'گفت‌وگوی محرمانه']);
    $this->actingAs($comment->user);
    $project = Project::factory()->for($comment->project->team)->create();
    $record = $comment->record;

    Livewire::test('record-discussion', compact('project', 'record'))->assertNotFound();
    $record->projects()->attach($project);
    $component = Livewire::test('record-discussion', compact('project', 'record'))->assertDontSee($comment->body);
    $record->projects()->updateExistingPivot($project, ['is_active' => false]);
    $component->call('addComment')->assertNotFound();
    $this->assertDatabaseCount('record_comments', 1);
});

it('lets a read-only member follow activity but forbids posting even via a forged action', function () {
    $comment = RecordComment::factory()->create();
    $project = $comment->project;
    $record = $comment->record;
    $reader = User::factory()->create();
    $this->actingAs($reader);

    Livewire::test('record-discussion', compact('project', 'record'))->assertForbidden();
    $project->team->members()->attach($reader, ['role' => 'member', 'project_access' => ['default' => ['view']]]);
    Livewire::test('record-discussion', compact('project', 'record'))
        ->assertSee($comment->body)->assertDontSee('ثبت دیدگاه')
        ->set('body', 'دیدگاه غیرمجاز')->call('addComment')->assertForbidden();

    $this->assertDatabaseCount('record_comments', 1);
});
