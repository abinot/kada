<?php

use App\Models\Project;
use App\Models\Record;
use App\Models\Team;
use App\Models\User;
use App\Services\RecordImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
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
        'name' => 'پروژه تست',
    ]);

    $this->actingAs($this->user);
});

it('toggles sort direction on repeated sort clicks', function () {
    Livewire::test('pages::projects.records.index', ['project' => $this->project])
        ->call('sort', 'title')
        ->assertSet('sortBy', 'title')
        ->assertSet('sortDir', 'asc')
        ->call('sort', 'title')
        ->assertSet('sortDir', 'desc')
        ->call('sort', 'created_at')
        ->assertSet('sortBy', 'created_at')
        ->assertSet('sortDir', 'asc');
});

it('sorts dynamically without duplicate rows and supports numeric values', function () {
    $r1 = Record::create(['title' => 'A']);
    $r2 = Record::create(['title' => 'B']);
    $r1->projects()->attach($this->project->id);
    $r2->projects()->attach($this->project->id);
    $r1->syncValues(['score' => 2]);
    $r2->syncValues(['score' => 10]);

    $component = Livewire::test('pages::projects.records.index', ['project' => $this->project])
        ->set('sortBy', 'score')
        ->set('sortType', 'numeric')
        ->set('sortDir', 'asc');

    $ids = $component->instance()->records->pluck('id')->all();

    expect($ids)->toBe([$r1->id, $r2->id]);
    expect($component->instance()->records->total())->toBe(2);
});

it('soft deletes records from project while keeping pivot and restores them', function () {
    $record = Record::create(['title' => 'قابل حذف']);
    $record->projects()->attach($this->project->id);

    $component = Livewire::test('pages::projects.records.index', ['project' => $this->project]);

    $component->call('deleteRecord', $record->id);

    expect(Record::onlyTrashed()->whereKey($record->id)->exists())->toBeTrue();
    expect($this->project->records()->count())->toBe(0);
    expect(DB::table('project_record')->where('record_id', $record->id)->exists())->toBeTrue();

    $component->set('showTrash', true);
    $trashedIds = $component->instance()->records->pluck('id')->all();
    expect($trashedIds)->toContain($record->id);

    $component->call('restoreRecord', $record->id);
    expect($record->fresh()->trashed())->toBeFalse();
    expect($this->project->fresh()->records()->pluck('records.id')->all())->toContain($record->id);
});

it('bulk restore and force delete are scoped to the current project', function () {
    $project2 = Project::create(['team_id' => $this->team->id, 'name' => 'پروژه دوم']);

    $record1 = Record::create(['title' => 'پروژه اول']);
    $record1->projects()->attach($this->project->id);
    $record1->delete();

    $record2 = Record::create(['title' => 'پروژه دوم']);
    $record2->projects()->attach($project2->id);
    $record2->delete();

    Livewire::test('pages::projects.records.index', ['project' => $this->project])
        ->set('selectedRecords', [(string) $record2->id])
        ->call('bulkForceDelete');

    expect(Record::withTrashed()->whereKey($record2->id)->exists())->toBeTrue();

    Livewire::test('pages::projects.records.index', ['project' => $this->project])
        ->set('selectedRecords', [(string) $record1->id])
        ->call('bulkRestore');

    expect($record1->fresh()->trashed())->toBeFalse();
    expect($record2->fresh()->trashed())->toBeTrue();
});

it('sets a null value while keeping the key and casts boolean strings in bulk edit', function () {
    $record = Record::create(['title' => 'رکورد']);
    $record->projects()->attach($this->project->id);
    $record->syncValues(['name' => 'علی', 'active' => true]);

    Livewire::test('pages::projects.records.index', ['project' => $this->project])
        ->set('selectedRecords', [(string) $record->id])
        ->set('bulkEditRows', [
            ['key' => 'name', 'value' => '', 'type' => 'string'],
            ['key' => 'active', 'value' => 'false', 'type' => 'boolean'],
        ])
        ->call('applyBulkEdit');

    $record = $record->fresh();
    expect($record->getValue('name'))->toBeNull();
    expect($record->values()->where('key', 'name')->exists())->toBeTrue();
    expect($record->getValue('active'))->toBeFalse();
});

it('casts false and zero strings as false in create and edit forms', function () {
    Livewire::test('pages::projects.records.create', ['project' => $this->project])
        ->set('rows', [
            ['key' => 'active', 'value' => 'false', 'type' => 'boolean'],
            ['key' => 'other', 'value' => '0', 'type' => 'boolean'],
        ])
        ->call('save');

    $record = Record::firstOrFail();
    expect($record->getValue('active'))->toBeFalse();
    expect($record->getValue('other'))->toBeFalse();

    Livewire::test('pages::projects.records.edit', ['project' => $this->project, 'record' => $record])
        ->set('rows', [
            ['key' => 'active', 'value' => false, 'type' => 'boolean'],
            ['key' => 'other', 'value' => true, 'type' => 'boolean'],
        ])
        ->call('save');

    $record = $record->fresh();
    expect($record->getValue('active'))->toBeFalse();
    expect($record->getValue('other'))->toBeTrue();
});

it('preserves uuid and uses destination project uuid during import', function () {
    $project2 = Project::create(['team_id' => $this->team->id, 'name' => 'مقصد']);
    $uuid = '01a1448b-2889-7166-83a1-0c3e09e8818b';

    $file = UploadedFile::fake()->createWithContent(
        'backup.json',
        json_encode(['projects' => []])
    );

    $records = [[
        'uuid' => $uuid,
        'title' => 'وارداتی',
        '_project_uuid' => $project2->uuid,
        'data' => ['name' => 'تست'],
    ]];

    $batch = app(RecordImporter::class)->import($this->project, $records, $file);

    $record = Record::where('uuid', $uuid)->first();

    expect($record)->not->toBeNull();
    expect($record->title)->toBe('وارداتی');
    expect($record->projects()->pluck('projects.id')->all())->toBe([$project2->id]);
    expect($batch->record_count)->toBe(1);
});

it('reverts imported records including soft deleted ones', function () {
    $file = UploadedFile::fake()->createWithContent('backup.json', json_encode(['projects' => []]));
    $batch = app(RecordImporter::class)->import($this->project, [[
        'title' => 'وارداتی',
        'data' => ['name' => 'تست'],
    ]], $file);

    $record = Record::where('import_batch_id', $batch->id)->firstOrFail();
    $record->delete();

    $count = app(RecordImporter::class)->revert($batch);

    expect($count)->toBe(1);
    expect(Record::withTrashed()->whereKey($record->id)->exists())->toBeFalse();
    expect($batch->fresh()->status)->toBe('reverted');
});

it('shows project page and soft deletes records from it', function () {
    $record = Record::create(['title' => 'رکورد صفحه']);
    $record->projects()->attach($this->project->id);

    $component = Livewire::test('pages::projects.show', ['project' => $this->project]);
    $component->assertOk()->call('deleteRecord', $record->id);

    expect(Record::onlyTrashed()->whereKey($record->id)->exists())->toBeTrue();
    expect(DB::table('project_record')->where('record_id', $record->id)->exists())->toBeTrue();
});

it('archives project from project page', function () {
    Livewire::test('pages::projects.show', ['project' => $this->project])
        ->call('deleteProject')
        ->assertRedirect();

    expect($this->project->fresh()->trashed())->toBeTrue();
});
