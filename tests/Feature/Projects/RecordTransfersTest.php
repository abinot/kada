<?php

use App\Jobs\ExpireRecordExport;
use App\Jobs\ProcessRecordTransfer;
use App\Models\ImportBatch;
use App\Models\Project;
use App\Models\Record;
use App\Models\User;
use App\Services\RecordExporter;
use App\Services\RecordImporter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

it('maps CSV columns to title and typed duplicate fields and checks every line again on submit', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner->currentTeam)->create();
    $this->actingAs($owner);
    $file = UploadedFile::fake()->createWithContent('customers.csv', "name,first,second,date\nرضا,2,10,2026-10-02\nعلی,3,4,2026-10-03\n");
    $page = Livewire::test('pages::projects.records.import', compact('project'))
        ->set('file', $file)->assertHasNoErrors()->assertSet('preview.total', 2)
        ->set('mapping.0.type', 'title')
        ->set('mapping.1.target', 'qty')->set('mapping.1.type', 'integer')
        ->set('mapping.2.target', 'qty')->set('mapping.2.type', 'integer')
        ->set('mapping.3.type', 'date')->call('prevalidate')->assertSet('preview.invalid_count', 0)
        ->set('confirmedBackup', true);

    $page->set('mapping.3.type', 'decimal')->call('import')->assertSet('preview.invalid_count', 2)->assertSee('سطر 2:');
    $this->assertDatabaseCount('records', 0);
    $this->assertDatabaseCount('import_batches', 0);
    $page->set('mapping.3.type', 'date')->call('prevalidate')->call('import')->assertHasNoErrors()->assertSee('تکمیل‌شده');

    $record = $project->records()->where('title', 'رضا')->sole();
    expect($record->rootValueAt('qty', 1)->typedValue())->toBe(10);
    expect($record->getValue('date')->format('Y-m-d'))->toBe('2026-10-02');
    expect($record->histories()->sole()->snapshot['rows'])->toHaveCount(3);
    $this->assertDatabaseHas('import_batches', ['record_count' => 2, 'status' => 'completed']);
});

it('reports physical NDJSON line numbers for malformed data and never partially imports', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner->currentTeam)->create();
    $this->actingAs($owner);
    $file = UploadedFile::fake()->createWithContent('bad.ndjson', "{\"title\":\"first\"}\n\n{bad}\n{\"data\":\"wrong\"}\n{\"uuid\":\"bad\"}");
    $service = app(RecordImporter::class);

    $preview = $service->preview($file, $project, includeRecords: false);

    expect($preview['invalid_count'])->toBe(3);
    expect($preview['valid_count'])->toBe(1);
    expect($preview['errors'][0])->toStartWith('سطر 3:');
    expect($preview['errors'][1])->toStartWith('سطر 4:');
    expect($preview['errors'][2])->toStartWith('سطر 5:');
    expect($preview)->not->toHaveKey('records');
    expect(fn () => $service->importFile($project, $file))->toThrow(ValidationException::class);
    $this->assertDatabaseCount('records', 0);
});

it('does not import into a destination that the actor cannot create records in', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $project = Project::factory()->for($owner->currentTeam)->create();
    $other = Project::factory()->for($owner->currentTeam)->create();
    $owner->currentTeam->members()->attach($member, ['role' => 'member', 'project_access' => [
        'default' => ['view'], 'projects' => [$project->id => ['view', 'create']],
    ]]);
    $file = UploadedFile::fake()->createWithContent('rows.json', json_encode([['title' => 'first'], ['title' => 'second', '_project_uuid' => $other->uuid]]));
    $this->actingAs($member);

    expect(fn () => app(RecordImporter::class)->importFile($project, $file))->toThrow(ValidationException::class);

    $this->assertDatabaseCount('records', 0);
});

it('queues a private import and streams it once as its original owner', function () {
    $disk = Storage::fake('local');
    Queue::fake([ProcessRecordTransfer::class]);
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner->currentTeam)->create();
    $this->actingAs($owner);
    $file = UploadedFile::fake()->createWithContent('large.ndjson', "{\"title\":\"first\",\"data\":{\"nested\":{\"value\":1,\"child\":false}}}\n{\"title\":\"second\"}\n");
    Livewire::test('pages::projects.records.import', compact('project'))->set('file', $file)
        ->set('confirmedBackup', true)->set('queueImport', true)->call('import')->assertHasNoErrors()->assertSee('در صف');
    $batch = ImportBatch::sole();
    Queue::assertPushed(ProcessRecordTransfer::class, fn (ProcessRecordTransfer $job): bool => $job->batchId === $batch->id);
    $disk->assertExists($batch->privatePath());
    $this->assertDatabaseCount('records', 0);
    auth()->logout();

    app()->call([new ProcessRecordTransfer($batch->id), 'handle']);
    app()->call([new ProcessRecordTransfer($batch->id), 'handle']);

    $this->assertDatabaseCount('records', 2);
    $this->assertDatabaseHas('import_batches', ['id' => $batch->id, 'record_count' => 2, 'status' => 'completed']);
    $record = $project->records()->where('title', 'first')->sole();
    expect($record->getValue('nested.child'))->toBeFalse();
    expect($record->histories()->sole()->user_id)->toBe($owner->id);
    $disk->assertMissing($batch->privatePath());
});

it('cleans queued input if project permissions change before execution', function () {
    $disk = Storage::fake('local');
    Queue::fake([ProcessRecordTransfer::class]);
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $project = Project::factory()->for($owner->currentTeam)->create();
    $project->team->members()->attach($member, ['role' => 'member']);
    $this->actingAs($member);
    $file = UploadedFile::fake()->createWithContent('batch.json', '[{"title":"first"}]');
    $batch = app(RecordImporter::class)->importFile($project, $file, queue: true);
    $project->team->members()->detach($member);

    app()->call([new ProcessRecordTransfer($batch->id), 'handle']);

    $this->assertDatabaseHas('import_batches', ['id' => $batch->id, 'status' => 'failed']);
    $this->assertDatabaseCount('records', 0);
    $disk->assertMissing($batch->privatePath());
});

it('limits a queued download to its owner and selected occurrence and expires the private output', function () {
    $this->freezeTime();
    $disk = Storage::fake('local');
    Queue::fake([ProcessRecordTransfer::class, ExpireRecordExport::class]);
    $owner = User::factory()->create();
    $another = User::factory()->create();
    $project = Project::factory()->for($owner->currentTeam)->create();
    $project->team->members()->attach($another, ['role' => 'admin']);
    $record = Record::factory()->create();
    $project->records()->attach($record);
    $record->syncRows([['key' => 'tag', 'value' => 'اول'], ['key' => 'tag', 'value' => 'دوم']]);
    $this->actingAs($owner);
    $column = $record->rootValueAt('tag', 1)->identity();
    Livewire::test('pages::projects.records.index', compact('project'))->set('selectedExportColumns', [$column])
        ->call('queueExport', 'ndjson')->assertSee('در صف');
    $batch = ImportBatch::sole();
    Queue::assertPushed(ProcessRecordTransfer::class, fn (ProcessRecordTransfer $job): bool => $job->batchId === $batch->id);
    $url = route('projects.records.export.download', ['current_team' => $project->team, 'project' => $project, 'batch' => $batch]);
    $this->get($url)->assertNotFound();

    app()->call([new ProcessRecordTransfer($batch->id), 'handle']);

    Queue::assertPushed(ExpireRecordExport::class);
    $disk->assertExists($batch->privatePath());
    $response = $this->get($url)->assertDownload($batch->original_filename);
    expect(json_decode($response->streamedContent(), true, flags: JSON_THROW_ON_ERROR)['data'])->toBe(['tag' => 'دوم']);
    $this->actingAs($another)->get($url)->assertNotFound();
    $this->travel(25)->hours();
    $this->actingAs($owner)->get($url)->assertNotFound();
    (new ExpireRecordExport($batch->uuid))->handle();
    $disk->assertMissing($batch->privatePath());
});

it('preserves duplicate and typed tree values across a JSON export and mapped import', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner->currentTeam)->create();
    $this->actingAs($owner);
    $record = Record::factory()->create();
    $project->records()->attach($record);
    $record->syncRows([['key' => 'tag', 'value' => 'اول'], ['key' => 'tag', 'value' => 'دوم'], ['key' => 'fee', 'type' => 'decimal', 'value' => '3.5']]);
    $record->syncValues(['parent' => ['value' => 'root', 'child' => false]]);
    $response = app(RecordExporter::class)->exportProject($project);
    ob_start();
    $response->sendContent();
    $file = UploadedFile::fake()->createWithContent('backup.json', ob_get_clean());

    $batch = app(RecordImporter::class)->importFile($project, $file);

    $copy = $batch->records()->sole();
    expect($copy->uuid)->not->toBe($record->uuid);
    expect($copy->rootValues()->where('key', 'tag')->pluck('value_string')->all())->toBe(['اول', 'دوم']);
    expect($copy->rootValueAt('fee')->value_type)->toBe('decimal');
    expect($copy->getValue('parent.child'))->toBeFalse();
});

it('rolls back the entire revert if one imported record was protected later', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $project = Project::factory()->for($owner->currentTeam)->create();
    $project->team->members()->attach($member, ['role' => 'member']);
    $this->actingAs($member);
    $file = UploadedFile::fake()->createWithContent('batch.json', '[{"title":"first"},{"title":"second"}]');
    $batch = app(RecordImporter::class)->importFile($project, $file);
    $project->records()->updateExistingPivot($batch->records()->max('id'), ['editor_memberships' => '[]']);

    Livewire::test('pages::projects.records.import', compact('project'))->assertDontSeeHtml('wire:click="revert(')
        ->call('revert', $batch->id)->assertForbidden();

    $this->assertDatabaseCount('records', 2);
    expect($batch->fresh()->status)->toBe('completed');
});
