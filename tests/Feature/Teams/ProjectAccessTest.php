<?php

use App\Models\Project;
use App\Models\Record;
use App\Models\Team;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->member = User::factory()->create();
    $this->team = Team::factory()->create();
    $this->team->members()->attach($this->owner, ['role' => 'owner']);
    $this->office = $this->team->projects()->create(['name' => 'دفتر مرکزی']);
    $this->private = $this->team->projects()->create(['name' => 'اطلاعات مدیریت']);
    $this->actingAs($this->owner);
});

it('applies the invitation permissions to the accepted member on lists and direct visits', function () {
    Livewire::test('pages::teams.invite-member-modal', ['team' => $this->team])
        ->set('invitePhone', $this->member->phone)
        ->set('accessLabel', 'حسابدار')
        ->set('defaultAccess', [])
        ->call('customizeAccess', $this->office->id)
        ->set('projectAccess.'.$this->office->id, ['view'])
        ->call('createInvitation')->assertHasNoErrors();

    expect($this->member->unreadNotifications()->sole()->data['body'])->toContain($this->team->name);
    $this->actingAs($this->member);
    Livewire::test('pages::teams.pending-invitations-modal')
        ->assertSee('حسابدار')
        ->call('acceptInvitation', $this->team->invitations()->sole()->code)->assertHasNoErrors();

    $this->get(route('khoneh', ['current_team' => $this->team]))->assertOk()
        ->assertSee($this->office->name)->assertDontSee($this->private->name);
    $this->get(route('projects.show', [$this->team, $this->office]))->assertOk();
    $this->get(route('projects.show', [$this->team, $this->private]))->assertForbidden();
    $this->get(route('projects.edit', [$this->team, $this->office]))->assertForbidden();
    $this->get(route('projects.create', [$this->team]))->assertForbidden();

    $newProject = $this->team->projects()->create(['name' => 'آینده']);
    expect($this->member->can('view', $newProject))->toBeFalse()
        ->and($this->member->can('createRecord', $this->office))->toBeFalse();
});

it('paginates the permitted workspace projects without exposing a hidden project', function () {
    $this->team->members()->attach($this->member, ['role' => 'member', 'project_access' => [
        'default' => ['view'], 'projects' => [$this->private->id => []],
    ]]);
    for ($index = 1; $index <= 12; $index++) {
        $this->team->projects()->create(['name' => 'پرونده '.$index]);
    }

    $this->actingAs($this->member);
    Livewire::test('khoneh.projects-list', ['team' => $this->team])
        ->assertSee('13 پروژه')->assertSee('پرونده 12')->assertDontSee($this->office->name)
        ->call('gotoPage', 2, 'projectsPage')->assertSee($this->office->name)->assertDontSee($this->private->name);
});

it('excludes inactive links from the project preview and write permissions', function () {
    $record = Record::create(['title' => 'رکورد غیرفعال']);
    $record->projects()->attach($this->office, ['is_active' => false]);

    Livewire::test('pages::projects.show', ['project' => $this->office])
        ->assertDontSee($record->title)->call('deleteRecord', $record->id)->assertNotFound();
    expect($this->owner->can('updateRecord', [$this->office, $record]))->toBeFalse()
        ->and($record->fresh()->trashed())->toBeFalse();
});

it('keeps old memberships open and lets a manager narrow a single project without granting administration', function () {
    $this->team->members()->attach($this->member, ['role' => 'member']);
    $admin = User::factory()->create();
    $this->team->members()->attach($admin, ['role' => 'admin']);
    expect($this->member->can('create', [Project::class, $this->team]))->toBeTrue()
        ->and($this->member->can('update', $this->office))->toBeTrue();

    $this->actingAs($admin);
    Livewire::test('pages::teams.edit', ['team' => $this->team])
        ->call('editAccess', $this->member->id)
        ->set('projectAccess', [$this->office->id => ['view', 'create']])
        ->call('saveAccess')->assertHasNoErrors();
    expect($this->member->can('update', $this->private))->toBeTrue()
        ->and($this->member->can('createRecord', $this->office))->toBeTrue()
        ->and($this->member->can('update', $this->office))->toBeFalse();

    $this->actingAs($this->member);
    Livewire::test('pages::teams.edit', ['team' => $this->team])->call('editAccess', $this->member->id)->assertForbidden();
});

it('protects individual records across shared links and keeps manager protection opt in', function () {
    $this->team->members()->attach($this->member, ['role' => 'member']);
    $record = Record::create(['title' => 'ثبت مدیریت', 'created_by' => $this->owner->id]);
    $record->projects()->attach([$this->office->id, $this->private->id]);
    expect($this->member->can('updateRecord', [$this->office, $record]))->toBeTrue();

    $panel = Livewire::test('record-protection', ['project' => $this->office, 'record' => $record])
        ->set('restricted', true)->call('save')->assertHasNoErrors();
    expect($this->member->can('updateRecord', [$this->private, $record]))->toBeFalse()
        ->and($this->member->can('deleteRecord', [$this->office, $record]))->toBeFalse()
        ->and($this->owner->can('updateRecord', [$this->office, $record]))->toBeTrue();

    $membershipId = $this->team->memberships()->where('user_id', $this->member->id)->sole()->id;
    $panel->set('editors', [(string) $membershipId])->call('save')->assertHasNoErrors();
    expect($this->member->can('updateRecord', [$this->office, $record]))->toBeTrue();

    Livewire::test('pages::projects.edit', ['project' => $this->office])
        ->set('protectManagerRecords', true)->call('save')->assertHasNoErrors();
    expect($this->member->can('updateRecord', [$this->office, $record]))->toBeFalse()
        ->and($this->member->can('createRecord', $this->office))->toBeTrue();
    $this->actingAs($this->member);
    Livewire::test('record-protection', ['project' => $this->office, 'record' => $record])
        ->set('restricted', false)->call('save')->assertForbidden();
});

it('changes one project without replacing the membership defaults and copies a named role to a new invite', function () {
    $this->team->members()->attach($this->member, ['role' => 'member', 'project_access' => [
        'label' => 'حسابدار', 'create_projects' => false, 'default' => [], 'projects' => [$this->office->id => ['view']],
    ]]);
    $membership = $this->team->memberships()->where('user_id', $this->member->id)->sole();
    $editor = Livewire::test('project-member-access', ['project' => $this->private])
        ->call('edit', $membership->id)->assertSet('rights', [])
        ->set('rights', ['view', 'create'])->call('save')->assertHasNoErrors();

    expect($this->member->can('createRecord', $this->private))->toBeTrue()
        ->and($this->member->can('createRecord', $this->office))->toBeFalse();
    $nextMember = User::factory()->create();
    Livewire::test('pages::teams.invite-member-modal', ['team' => $this->team])->assertSee('حسابدار')
        ->call('copyAccess', $membership->id)->assertSet('accessLabel', 'حسابدار')
        ->set('invitePhone', $nextMember->phone)->call('createInvitation')->assertHasNoErrors();
    $editor->call('edit', $membership->id)->call('save', true)->assertHasNoErrors();
    expect($this->member->can('view', $this->private))->toBeFalse()
        ->and($this->member->can('view', $this->office))->toBeTrue()
        ->and($this->team->invitations()->sole()->project_access['projects'][$this->private->id])->toBe(['view', 'create']);

    $this->actingAs($this->member);
    Livewire::test('project-member-access', ['project' => $this->office])->assertForbidden();
});

it('refuses to assign another workspace project or to invite an owner', function () {
    $other = $this->owner->personalTeam()->projects()->create(['name' => 'شخصی']);
    Livewire::test('pages::teams.invite-member-modal', ['team' => $this->team])
        ->set('invitePhone', $this->member->phone)
        ->set('projectAccess', [$other->id => ['view']])->call('createInvitation')->assertHasErrors('projectAccess')
        ->set('inviteRole', 'owner')->call('createInvitation')->assertHasErrors('inviteRole');
    expect($this->team->invitations()->count())->toBe(0);
});
