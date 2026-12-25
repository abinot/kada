<?php

use App\Core\Plugins\PluginRecordData;
use App\Jobs\ProcessWorkspaceBackup;
use App\Models\ImportBatch;
use App\Models\Plugin;
use App\Models\PluginActivation;
use App\Models\Project;
use App\Models\Record;
use App\Models\RecordComment;
use App\Models\Team;
use App\Models\User;
use App\Services\Backups\WorkspaceArchive;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->withoutVite();
    config(['operations.backups.key' => Str::random(40), 'operations.monitor.endpoint' => null]);
});

it('restores an isolated workspace with shared records, typed trees, history, plugins and private files', function () {
    $disk = Storage::fake('local');
    $owner = User::factory()->create();
    $editor = User::factory()->create();
    $team = $owner->currentTeam;
    $team->members()->attach($editor, ['role' => 'member']);
    $project = Project::factory()->for($team)->create(['name' => 'کتابخانه', 'protect_manager_records' => true]);
    $other = Project::factory()->for($team)->create();
    $foreign = Project::factory()->for($editor->currentTeam)->create();
    $record = Record::factory()->create(['title' => 'محرمانه', 'created_by' => $editor->id]);
    $record->projects()->attach($project, ['added_by' => $owner->id]);
    $record->projects()->attach($other, ['is_active' => false, 'editor_memberships' => '[]']);
    $related = Record::factory()->create(['title' => 'مرتبط']);
    $related->projects()->attach($project);
    $foreign->records()->attach(Record::factory()->create(['title' => 'بیرونی']));
    $record->syncRows([['key' => 'key', 'value' => 'اول'], ['key' => 'key', 'value' => 'دوم']]);
    $parent = $record->rootValueAt('key', 1);
    $child = $record->values()->create(['parent_id' => $parent->id, 'key' => 'qty', 'label' => 'تعداد', 'value_type' => 'decimal', 'value_number' => '12.000001']);
    $record->values()->create(['parent_id' => $child->id, 'key' => 'paid', 'value_type' => 'boolean', 'value_boolean' => false]);
    $record->setValue('link', $related->id, 'relation');
    $attachment = $record->values()->create(['key' => 'file', 'value_type' => 'attachment', 'value_string' => 'مدرک.pdf', 'attachment_token' => (string) Str::uuid()]);
    $disk->put($attachment->attachmentPath($record), str_repeat("\0binary", 40000));
    $record->completeInitialHistory();
    $template = Record::factory()->create(['title' => 'الگو']);
    $plugin = app(PluginRecordData::class);
    foreach (['__kind' => 'template', '__scope_type' => 'team', '__scope_id' => (string) $team->id] as $key => $value) {
        $plugin->set($template, 'framework', $key, $value);
    }
    $plugin->set($record, 'framework', '__applied_template', $template->uuid);
    $plugin->set($record, 'framework', '__reminders', [
        'review' => ['project_id' => $project->id, 'next_at' => '2027-02-01 09:00:00'],
        'foreign' => ['project_id' => $foreign->id],
    ], 'json');
    $plugin->set($record, 'reminder', 'recipient_ids', [$owner->id, 999999], 'json');
    RecordComment::create(['project_id' => $project->id, 'record_id' => $record->id, 'user_id' => $editor->id, 'user_name' => $editor->name, 'body' => 'پیام']);
    $params = ['current_team' => $team];

    $this->actingAs($owner)->post(route('backups.store', $params))->assertRedirectToRoute('backups.index', $params);
    $this->assertDatabaseHas('workspace_backups', ['operation' => 'export', 'status' => 'completed']);
    $this->get(route('backups.index', $params))->assertSee('دانلود');
    $uuid = DB::table('workspace_backups')->sole()->uuid;
    $response = $this->get(route('backups.download', $params + ['backup' => $uuid]))->assertDownload('kada-'.$uuid.'.kada');
    $bytes = $response->streamedContent();
    expect($bytes)->not->toContain('محرمانه', 'binary');
    $this->post(route('backups.restore', $params), ['confirm' => 1, 'archive' => UploadedFile::fake()->createWithContent('archive.kada', $bytes)])
        ->assertRedirectToRoute('backups.index', $params);

    $this->assertDatabaseHas('workspace_backups', ['operation' => 'restore', 'status' => 'completed']);
    $copy = Team::findOrFail(DB::table('workspace_backups')->where('operation', 'restore')->value('restored_team_id'));
    expect($copy->members()->sole()->is($owner))->toBeTrue();
    expect($copy->projects()->count())->toBe(2);
    $restoredProject = $copy->projects()->where('name', 'کتابخانه')->sole();
    expect($restoredProject->uuid)->not->toBe($project->uuid);
    expect($restoredProject->protect_manager_records)->toBeTrue();
    $restored = $restoredProject->records()->where('title', 'محرمانه')->sole();
    expect($restored->uuid)->not->toBe($record->uuid);
    expect($restored->created_by)->toBe($editor->id);
    expect($restored->projects()->count())->toBe(2);
    $this->assertDatabaseHas('project_record', ['record_id' => $restored->id, 'is_active' => false, 'editor_memberships' => '[]']);
    expect($restored->rootValueAt('key')->typedValue())->toBe('اول');
    $second = $restored->rootValueAt('key', 1);
    expect($second->typedValue())->toBe('دوم');
    $decimal = $second->children()->sole();
    expect($decimal->typedValue())->toBe('12.000001');
    expect($decimal->children()->sole()->typedValue())->toBeFalse();
    expect($restored->getValue('link'))->toBe($restoredProject->records()->where('title', 'مرتبط')->sole()->id);
    $file = $restored->rootValueAt('file');
    expect($file->attachment_token)->not->toBe($attachment->attachment_token);
    expect($disk->get($file->attachmentPath($restored)))->toBe(str_repeat("\0binary", 40000));
    $snapshot = collect($restored->histories()->sole()->snapshot['rows']);
    expect($snapshot->firstWhere('key', 'file')['token'])->toBe($file->attachment_token);
    $templateUuid = $plugin->get($restored, 'framework', '__applied_template');
    expect($templateUuid)->not->toBe($template->uuid);
    expect($plugin->get(Record::whereUuid($templateUuid)->sole(), 'framework', '__scope_id'))->toBe((string) $copy->id);
    expect(json_decode($plugin->get($restored, 'framework', '__reminders'), true))->toBe([
        'review' => ['project_id' => $restoredProject->id, 'next_at' => '2027-02-01 09:00:00'],
    ]);
    expect(json_decode($plugin->get($restored, 'reminder', 'recipient_ids'), true))->toBe([$owner->id]);
    $this->assertDatabaseHas('record_comments', ['record_id' => $restored->id, 'project_id' => $restoredProject->id, 'body' => 'پیام']);
    $this->assertDatabaseCount('records', 7);
    expect($owner->fresh()->current_team_id)->toBe($team->id);
});

it('rolls back every row and private file when the archive is truncated after the attachment', function () {
    $disk = Storage::fake('local');
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner->currentTeam)->create();
    $record = Record::factory()->create();
    $record->projects()->attach($project);
    $file = $record->values()->create(['key' => 'file', 'value_type' => 'attachment', 'value_string' => 'file.txt', 'attachment_token' => (string) Str::uuid()]);
    $disk->put($file->attachmentPath($record), 'private');
    $params = ['current_team' => $owner->currentTeam];
    $this->actingAs($owner)->post(route('backups.store', $params));
    $path = WorkspaceArchive::path(DB::table('workspace_backups')->sole()->uuid);
    $truncated = substr($disk->get($path), 0, -1);

    $this->post(route('backups.restore', $params), ['confirm' => 1, 'archive' => UploadedFile::fake()->createWithContent('bad.kada', $truncated)]);

    $this->assertDatabaseHas('workspace_backups', ['operation' => 'restore', 'status' => 'failed']);
    $this->assertDatabaseCount('teams', 1);
    $this->assertDatabaseCount('records', 1);
    expect($disk->allFiles('record-files'))->toBe([$file->attachmentPath($record)]);
    expect($disk->allFiles('workspace-backups'))->toBe([$path]);
});

it('remaps scoped plugin and import identifiers and leaves credentials, grants and other projects behind', function () {
    Storage::fake('local');
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner->currentTeam)->create();
    $foreign = Project::factory()->create();
    $batch = ImportBatch::create([
        'team_id' => $project->team_id, 'project_id' => $project->id, 'user_id' => $owner->id,
        'original_filename' => 'list.json', 'format' => 'json', 'metadata' => ['destinations' => [$project->id]],
    ]);
    $record = Record::factory()->create(['import_batch_id' => $batch->id]);
    $record->projects()->attach([$project->id, $foreign->id]);
    $data = app(PluginRecordData::class);
    $data->set($record, 'connector', 'api_result:'.$foreign->id, 'other-project-data');
    $data->set($record, 'automation', 'last_rule:'.$project->id, 'rule');
    $status = $data->set($record, 'reminder', 'status', 'pending');
    $status->update(['value_text' => json_encode(['project_id' => $project->id, 'owner_id' => $owner->id, 'history' => [['user_id' => 999999]]])]);
    $plugin = Plugin::create([
        'name' => 'تست', 'slug' => 'sample', 'type' => 'plugin', 'version' => '1.0.0', 'status' => 'installed',
        'manifest' => ['settings' => ['project' => ['type' => 'project'], 'credential' => ['type' => 'secret']]],
    ]);
    $plugin->activations()->create([
        'scope_type' => 'team', 'scope_id' => $project->team_id, 'scope_key' => 'team:'.$project->team_id,
        'enabled' => true, 'permissions' => ['records.update'], 'settings' => ['project' => $project->uuid, 'credential' => 'private-key'],
    ]);
    $params = ['current_team' => $owner->currentTeam];

    $this->actingAs($owner)->post(route('backups.store', $params));
    $uuid = DB::table('workspace_backups')->sole()->uuid;
    $archive = Storage::disk('local')->get(WorkspaceArchive::path($uuid));
    $this->post(route('backups.restore', $params), ['confirm' => 1, 'archive' => UploadedFile::fake()->createWithContent('archive.kada', $archive)]);

    $copy = Team::findOrFail(DB::table('workspace_backups')->where('operation', 'restore')->value('restored_team_id'));
    $copyProject = $copy->projects()->sole();
    $restored = $copyProject->records()->sole();
    expect($restored->importBatch->metadata['destinations'])->toBe([$copyProject->id]);
    expect($data->get($restored, 'automation', 'last_rule:'.$copyProject->id))->toBe('rule');
    expect($data->all($restored, 'connector'))->toBeEmpty();
    $state = json_decode($restored->pluginValues('reminder')->sole()->value_text, true);
    expect($state)->toBe(['project_id' => $copyProject->id, 'owner_id' => $owner->id, 'history' => [['user_id' => null]]]);
    $activation = PluginActivation::where('scope_key', 'team:'.$copy->id)->sole();
    expect($activation->settings)->toBe(['project' => $copyProject->uuid]);
    expect($activation->enabled)->toBeFalse();
    expect($activation->permissions)->toBeNull();
});

it('does not give workspace exports or restores to admins or members', function (string $role) {
    $team = User::factory()->create()->currentTeam;
    $user = User::factory()->create();
    $team->members()->attach($user, ['role' => $role]);
    $params = ['current_team' => $team];

    $this->actingAs($user)->post(route('backups.store', $params))->assertForbidden();
    $this->post(route('backups.restore', $params))->assertForbidden();
    $this->get(route('backups.download', $params + ['backup' => Str::uuid()]))->assertForbidden();
    $this->assertDatabaseCount('workspace_backups', 0);
})->with(['admin', 'member']);

it('rechecks ownership in the worker after a queued request', function () {
    Storage::fake('local');
    Queue::fake([ProcessWorkspaceBackup::class]);
    $user = User::factory()->create();
    $team = $user->currentTeam;
    $this->actingAs($user)->post(route('backups.store', ['current_team' => $team]));
    $operation = DB::table('workspace_backups')->sole();
    Queue::assertPushed(ProcessWorkspaceBackup::class, fn (ProcessWorkspaceBackup $job) => $job->uuid === $operation->uuid);
    $team->members()->updateExistingPivot($user->id, ['role' => 'admin']);

    app()->call([new ProcessWorkspaceBackup($operation->uuid), 'handle']);

    $this->assertDatabaseHas('workspace_backups', ['uuid' => $operation->uuid, 'status' => 'failed']);
});

it('recovers a large server-side archive once per job and allows removal without deleting the restored team', function () {
    $disk = Storage::fake('local');
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner->currentTeam)->create();
    $project->records()->attach(Record::factory()->count(105)->create());
    $params = ['current_team' => $owner->currentTeam];
    $this->actingAs($owner)->post(route('backups.store', $params));
    $uuid = DB::table('workspace_backups')->sole()->uuid;
    $params['backup'] = $uuid;

    $this->post(route('backups.recover', $params), ['confirm' => '1'])->assertRedirect();
    $restore = DB::table('workspace_backups')->where('operation', 'restore')->sole();
    app()->call([new ProcessWorkspaceBackup($restore->uuid, $uuid), 'handle']);

    $this->assertDatabaseCount('teams', 2);
    expect(Team::findOrFail($restore->restored_team_id)->projects()->sole()->records()->count())->toBe(105);
    $disk->assertExists(WorkspaceArchive::path($uuid));
    $this->delete(route('backups.destroy', $params))->assertRedirect();
    $disk->assertMissing(WorkspaceArchive::path($uuid));
    $this->assertDatabaseMissing('workspace_backups', ['uuid' => $uuid]);
    $this->assertDatabaseCount('teams', 2);
});

it('rejects unrelated uploads and missing restore confirmation before enqueueing', function () {
    $user = User::factory()->create();
    $url = route('backups.restore', ['current_team' => $user->currentTeam]);

    $this->actingAs($user)->post($url)->assertSessionHasErrors(['archive' => 'فایل پشتیبان را انتخاب کنید.', 'confirm' => 'ساخت میزکار جدید را تأیید کنید.']);
    $this->post($url, ['confirm' => 1, 'archive' => UploadedFile::fake()->createWithContent('bad.kada', 'other')])
        ->assertSessionHasErrors(['archive' => 'فایل پشتیبان کادا معتبر نیست.']);
    $this->assertDatabaseCount('workspace_backups', 0);
});

it('denies cross-workspace download and restore and prunes only expired files', function () {
    $disk = Storage::fake('local');
    $owner = User::factory()->create();
    $other = Team::factory()->create();
    $other->members()->attach($owner, ['role' => 'owner']);
    $params = ['current_team' => $owner->currentTeam];
    $this->actingAs($owner)->post(route('backups.store', $params));
    $uuid = DB::table('workspace_backups')->sole()->uuid;
    $path = WorkspaceArchive::path($uuid);

    $this->get(route('backups.download', ['current_team' => $other, 'backup' => $uuid]))->assertNotFound();
    $this->post(route('backups.restore', ['current_team' => $other]), ['confirm' => 1, 'archive' => UploadedFile::fake()->createWithContent('other.kada', $disk->get($path))]);
    $this->assertDatabaseHas('workspace_backups', ['team_id' => $other->id, 'operation' => 'restore', 'status' => 'failed']);
    $this->assertDatabaseCount('teams', 2);
    $this->travel(25)->hours();
    $this->get(route('backups.download', $params + ['backup' => $uuid]))->assertNotFound();
    $this->post(route('backups.store', $params));
    $this->artisan('kada:backups:prune')->assertSuccessful();
    $disk->assertMissing($path);
    $this->assertDatabaseCount('workspace_backups', 1);
});
