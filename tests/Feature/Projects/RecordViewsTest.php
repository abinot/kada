<?php

use App\Models\Project;
use App\Models\Record;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

it('applies a shared sort filter and occurrence when the original column id disappears', function () {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $project = Project::factory()->for($owner->currentTeam)->create();
    $project->team->members()->attach($viewer, ['role' => 'member', 'project_access' => ['default' => ['view']]]);
    $records = Record::factory()->count(4)->create();
    foreach ($records as $index => $record) {
        $record->projects()->attach($project);
        $record->syncRows([
            ['key' => 'qty', 'type' => 'integer', 'value' => $index],
            ['key' => 'qty', 'type' => 'integer', 'value' => [5, 10, 2, 3][$index]],
            ['key' => 'date', 'type' => 'date', 'value' => '2026-01-0'.($index + 1)],
        ]);
    }
    $column = collect($project->columnDefinitions())->firstWhere('occurrence', 1);
    $this->actingAs($owner);
    Livewire::test('pages::projects.records.index', compact('project'))
        ->set('selectedColumns', [$column['id']])->call('sort', $column['id'])
        ->set('newFilterKey', 'date')->set('newFilterOperator', 'lt')->set('newFilterValue', '2026-01-04')->call('addFilter')
        ->set('viewName', 'گزارش روزانه')->set('shareView', true)->call('saveView')->assertHasNoErrors();
    $view = DB::table('record_views')->sole();
    $records[0]->delete();
    $this->actingAs($viewer);

    $page = Livewire::test('pages::projects.records.index', compact('project'))->assertSee('گزارش روزانه')
        ->call('applyView', $view->id)->assertHasNoErrors()->assertSet('sortDir', 'asc');

    expect($page->instance()->records->pluck('id')->all())->toBe([$records[2]->id, $records[1]->id]);
    expect($page->get('selectedColumns'))->toBe([$records[1]->rootValueAt('qty', 1)->identity()]);
    $page->call('deleteView', $view->id)->assertNotFound();
    $this->assertDatabaseHas('record_views', ['id' => $view->id]);
});

it('keeps private views scoped to the owning user and project', function () {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $project = Project::factory()->for($owner->currentTeam)->create();
    $second = Project::factory()->for($owner->currentTeam)->create();
    $project->team->members()->attach($viewer, ['role' => 'member']);
    $this->actingAs($owner);
    Livewire::test('pages::projects.records.index', compact('project'))->set('viewName', 'نمای خصوصی')
        ->set('search', 'محرمانه')->call('saveView')->assertHasNoErrors();
    $id = DB::table('record_views')->sole()->id;

    Livewire::test('pages::projects.records.index', ['project' => $second])->call('applyView', $id)->assertNotFound();
    $this->actingAs($viewer);
    Livewire::test('pages::projects.records.index', compact('project'))->assertDontSee('نمای خصوصی')
        ->call('applyView', $id)->assertNotFound();
});

it('blocks mixed protected selections before bulk writes and hides unavailable actions', function (string $action) {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $project = Project::factory()->for($owner->currentTeam)->create();
    $project->team->members()->attach($member, ['role' => 'member']);
    $first = Record::factory()->create();
    $second = Record::factory()->create();
    $first->projects()->attach($project);
    $second->projects()->attach($project, ['editor_memberships' => '[]']);
    $this->actingAs($member);

    Livewire::test('pages::projects.records.index', compact('project'))
        ->set('selectedRecords', [(string) $first->id, (string) $second->id])
        ->assertDontSeeHtml('wire:click="openBulkEdit"')
        ->set('bulkEditRows', [['type' => 'string', 'key' => 'status', 'value' => 'done']])
        ->call($action)->assertForbidden();

    $this->assertNotSoftDeleted($first);
    $this->assertNotSoftDeleted($second);
    $this->assertDatabaseMissing('record_values', ['key' => 'status']);
})->with(['bulkDelete', 'applyBulkEdit']);

it('checks create and edit access on form visits and on subsequent requests', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $project = Project::factory()->for($owner->currentTeam)->create();
    $project->team->members()->attach($member, ['role' => 'member']);
    $record = Record::factory()->create(['title' => 'اصلی']);
    $record->projects()->attach($project);
    $this->actingAs($member);
    $edit = Livewire::test('pages::projects.records.edit', compact('project', 'record'))->set('title', 'تغییر');
    $project->team->memberships()->where('user_id', $member->id)->sole()->update(['project_access' => ['default' => ['view']]]);

    $edit->call('save')->assertForbidden();
    Livewire::test('pages::projects.records.create', compact('project'))->assertForbidden();
    Livewire::test('pages::projects.records.import', compact('project'))->assertForbidden();
    Livewire::test('pages::projects.records.index', compact('project'))->assertDontSee('رکورد جدید')->assertDontSee('ورود داده');

    expect($record->fresh()->title)->toBe('اصلی');
});

it('limits the table eager load to visible roots and treats missing fields as empty', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner->currentTeam)->create();
    $withFields = Record::factory()->create();
    $empty = Record::factory()->create();
    $project->records()->attach([$withFields->id, $empty->id]);
    $withFields->syncValues(['visible' => ['value' => 'اصل', 'child' => 'زیرشاخه'], 'hidden' => 'پنهان']);
    $this->actingAs($owner);

    $page = Livewire::test('pages::projects.records.index', compact('project'))->set('selectedColumns', ['visible']);

    expect($page->instance()->records->firstWhere('id', $withFields->id)->rootValues->pluck('key')->all())->toBe(['visible']);
    $page->set('newFilterKey', 'visible')->set('newFilterOperator', 'empty')->call('addFilter')->assertHasNoErrors();
    expect($page->instance()->records->pluck('id')->all())->toBe([$empty->id]);
});
