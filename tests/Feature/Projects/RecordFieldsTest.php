<?php

use App\Core\Plugins\PluginRecordData;
use App\Models\Project;
use App\Models\Record;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Plugins\Framework\FrameworkService;

it('keeps title and note when editing only a field and refuses a stale form after a concurrent addition', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner->currentTeam)->create();
    $record = Record::factory()->create(['title' => 'عنوان اصلی', 'note' => 'یادداشت مهم']);
    $record->projects()->attach($project);
    $record->setValue('name', 'رضا');
    $this->actingAs($owner);

    Livewire::test('pages::projects.records.edit', compact('project', 'record'))
        ->assertSet('title', 'عنوان اصلی')->assertSet('note', 'یادداشت مهم')
        ->set('rows.0.value', 'علی')->call('save')->assertHasNoErrors();

    $this->assertDatabaseHas('records', ['id' => $record->id, 'title' => 'عنوان اصلی', 'note' => 'یادداشت مهم']);
    $form = Livewire::test('pages::projects.records.edit', compact('project', 'record'))->set('rows.0.value', 'سارا');
    $record->setValue('new_field', 'همزمان');
    $form->call('save')->assertHasErrors('revision')->assertSee('بارگذاری مجدد');
    expect($record->getValue('name'))->toBe('علی');
    expect($record->getValue('new_field'))->toBe('همزمان');
});

it('requires framework edits even when a template is applied after the free form opens', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner->currentTeam)->create();
    $record = Record::factory()->create(['title' => 'مبنا']);
    $record->projects()->attach($project);
    $record->completeInitialHistory();
    $version = $record->histories()->sole();
    $this->actingAs($owner);
    $form = Livewire::test('pages::projects.records.edit', compact('project', 'record'))->set('title', 'ویرایش آزاد');
    $template = Record::factory()->create();
    app(PluginRecordData::class)->set($record, FrameworkService::PLUGIN, FrameworkService::KEY_APPLIED_TEMPLATE, $template->uuid);
    $record->update(['title' => 'دارای چهارچوب']);

    $form->call('save')->assertForbidden();
    Livewire::test('pages::projects.records.edit', compact('project', 'record'))->assertDontSee('ذخیره تغییرات');
    Livewire::test('pages::projects.records.index', compact('project'))->set('selectedRecords', [(string) $record->id])
        ->assertDontSeeHtml('wire:click="openBulkEdit"')->set('bulkEditRows', [['key' => 'name', 'type' => 'string', 'value' => 'آزاد']])
        ->call('applyBulkEdit')->assertForbidden();
    Livewire::test('pages::projects.records.show', compact('project', 'record'))->assertDontSee('بازیابی این نسخه')
        ->call('restoreVersion', $version->id)->assertForbidden();

    expect($record->fresh()->title)->toBe('دارای چهارچوب');
    expect($record->getValue('name'))->toBeNull();
});

it('excludes inactive project links from lists, column discovery, direct visits, downloads and relations', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner->currentTeam)->create();
    $record = Record::factory()->create(['title' => 'رکورد غیرفعال']);
    $record->projects()->attach($project, ['is_active' => false]);
    $record->setValue('secret_only', 'غیرفعال');
    $this->actingAs($owner);
    $params = ['project' => $project, 'record' => $record, 'current_team' => $project->team];

    Livewire::test('pages::projects.records.index', compact('project'))->assertDontSee('رکورد غیرفعال')->assertDontSee('secret_only');
    Livewire::test('pages::projects.records.create', compact('project'))
        ->set('rows', [['key' => 'link', 'type' => 'relation', 'value' => $record->id]])
        ->call('save')->assertHasErrors('rows.0.value');
    $this->get(route('projects.records.show', $params))->assertNotFound();
    $this->get(route('projects.records.edit', $params))->assertNotFound();
    $this->get(route('projects.records.attachment', $params + ['value' => $record->rootValueAt('secret_only')->id]))->assertNotFound();

    expect($project->columnDefinitions())->toBeEmpty();
    expect($project->records()->count())->toBe(1);
});

it('round trips numeric dates formulas and links through both free forms and recomputes on bulk changes', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner->currentTeam)->create();
    $target = Record::factory()->create(['title' => 'مقصد رابطه']);
    $target->projects()->attach($project);
    $this->actingAs($owner);

    Livewire::test('pages::projects.records.create', compact('project'))
        ->set('title', 'صورتحساب')
        ->set('rows', [
            ['key' => 'total', 'type' => 'formula', 'value' => '({price} + 2) * {qty} - 1 / 2'],
            ['key' => 'price', 'type' => 'decimal', 'value' => '10.25'],
            ['key' => 'qty', 'type' => 'integer', 'value' => '۳'],
            ['key' => 'due', 'type' => 'date', 'value' => '2028-02-29'],
            ['key' => 'time', 'type' => 'datetime', 'value' => '2028-02-29T14:34:02'],
            ['key' => 'customer', 'type' => 'relation', 'value' => (string) $target->id],
        ])->call('save')->assertHasNoErrors();

    $record = $project->records()->where('title', 'صورتحساب')->sole();
    expect($record->getValue('total'))->toBe('36.250000');
    expect($record->getValue('customer'))->toBe($target->id);
    Livewire::test('pages::projects.records.show', compact('project', 'record'))->assertSee('مقصد رابطه')->assertSee('36.250000');
    Livewire::test('pages::projects.records.edit', compact('project', 'record'))
        ->assertSet('rows.0.value', '({price} + 2) * {qty} - 1 / 2')->assertSet('rows.1.type', 'decimal')
        ->assertSet('rows.3.value', '2028-02-29')->assertSet('rows.4.value', '2028-02-29T14:34:02')
        ->set('rows.2.value', '4')->call('save')->assertHasNoErrors();
    expect($record->getValue('total'))->toBe('48.500000');
    Livewire::test('pages::projects.records.index', compact('project'))
        ->set('selectedRecords', [(string) $record->id])->set('bulkEditRows', [['key' => 'price', 'type' => 'decimal', 'value' => '0']])
        ->call('applyBulkEdit')->assertHasNoErrors();
    expect($record->getValue('total'))->toBe('7.500000');
});

it('rejects bad typed values before writing a record', function (string $type, mixed $value) {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner->currentTeam)->create();
    $this->actingAs($owner);

    Livewire::test('pages::projects.records.create', compact('project'))
        ->set('rows', [['key' => 'field', 'type' => $type, 'value' => $value]])
        ->call('save')->assertHasErrors('rows.0.value');

    $this->assertDatabaseCount('records', 0);
})->with([
    'invalid leap day' => ['date', '2026-02-29'],
    'decimal precision' => ['decimal', '1.0000001'],
    'invalid integer' => ['integer', '12.2'],
    'numeric overflow' => ['decimal', '100000000000000'],
    'unknown reference' => ['formula', '{fee} + 1'],
    'division by zero' => ['formula', '4 / (1 - 1)'],
    'functions' => ['formula', 'abs(12)'],
    'forged attachment' => ['attachment', 'private/file.pdf'],
]);

it('forbids linking an inaccessible record from a different project', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner->currentTeam)->create();
    $other = Project::factory()->create();
    $target = Record::factory()->create();
    $target->projects()->attach($other);
    $this->actingAs($owner);

    Livewire::test('pages::projects.records.create', compact('project'))
        ->set('rows', [['key' => 'link', 'type' => 'relation', 'value' => $target->id]])
        ->call('save')->assertHasErrors('rows.0.value');

    $this->assertDatabaseMissing('project_record', ['project_id' => $project->id]);
});

it('stores attachments privately and checks the full project and record scope on every download', function () {
    $disk = Storage::fake('local');
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner->currentTeam)->create();
    $this->actingAs($owner);
    Livewire::test('pages::projects.records.create', compact('project'))
        ->set('rows', [['key' => 'file', 'type' => 'attachment', 'value' => '']])
        ->set('uploads.0', UploadedFile::fake()->createWithContent('گزارش.txt', 'private attachment'))
        ->call('save')->assertHasNoErrors();

    $record = $project->records()->sole();
    $file = $record->rootValues()->sole();
    $disk->assertExists($file->attachmentPath($record));
    $params = ['current_team' => $project->team, 'project' => $project, 'record' => $record, 'value' => $file->id];
    $link = route('projects.records.attachment', $params);
    $response = $this->get($link)->assertDownload()->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($response->headers->get('Content-Disposition'))->toContain(rawurlencode('گزارش.txt'));
    expect($response->streamedContent())->toBe('private attachment');
    Livewire::test('pages::projects.records.show', compact('record', 'project'))->assertSee($link)->assertDontSee($file->attachment_token);

    $other = Record::factory()->create();
    $other->projects()->attach($project);
    $this->get(route('projects.records.attachment', ['record' => $other] + $params))->assertNotFound();
    $this->actingAs(User::factory()->create())->get($link)->assertForbidden();
});

it('diffs and restores duplicate and nested fields without replacing plugin data', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner->currentTeam)->create();
    $this->actingAs($owner);
    $record = Record::factory()->create(['title' => 'نسخه اول']);
    $record->projects()->attach($project);
    $record->syncRows([['key' => 'tag', 'value' => 'الف'], ['key' => 'tag', 'value' => 'ب']]);
    $record->syncValues(['contact' => ['value' => 'نام', 'phone' => '123']]);
    $record->completeInitialHistory();
    $initial = $record->histories()->sole();
    $before = $record->historySnapshot();
    $record->rootValueAt('tag', 1)->updateValue('ج');
    $record->removeValue('contact');
    $record->update(['title' => 'نسخه دوم']);
    $change = $record->logChanges($before);
    $plugin = app(PluginRecordData::class);
    $plugin->set($record, 'example', 'tag', 'خصوصی');

    expect($change->changes['data.tag#2'])->toBe(['old' => 'ب', 'new' => 'ج']);
    Livewire::test('pages::projects.records.show', compact('record', 'project'))
        ->call('compareVersion', $initial->id)->assertSee('tag#2')->assertSee('contact.phone')
        ->call('restoreVersion', $initial->id)->assertHasNoErrors()->assertSee('نسخه اول');

    $record->refresh();
    expect($record->title)->toBe('نسخه اول');
    expect($record->rootValues()->where('key', 'tag')->pluck('value_string')->all())->toBe(['الف', 'ب']);
    expect($record->getValue('contact.phone'))->toBe('123');
    expect($plugin->get($record, 'example', 'tag'))->toBe('خصوصی');
    $this->assertDatabaseHas('record_histories', ['record_id' => $record->id, 'action' => 'version_restored', 'user_id' => $owner->id]);
});

it('checks permissions after mount for restore and rejects a version from another record', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $project = Project::factory()->for($owner->currentTeam)->create();
    $project->team->members()->attach($member, ['role' => 'member']);
    $record = Record::factory()->create(['title' => 'اصل']);
    $other = Record::factory()->create();
    $project->records()->attach([$record->id, $other->id]);
    $record->completeInitialHistory();
    $other->completeInitialHistory();
    $record->update(['title' => 'نسخه جدید']);
    $this->actingAs($member);
    Livewire::test('pages::projects.records.show', compact('project', 'record'))->call('restoreVersion', $other->histories()->sole()->id)->assertNotFound();
    $page = Livewire::test('pages::projects.records.show', compact('project', 'record'));
    $project->records()->updateExistingPivot($record->id, ['editor_memberships' => '[]']);

    $page->call('restoreVersion', $record->histories()->sole()->id)->assertForbidden();

    expect($record->fresh()->title)->toBe('نسخه جدید');
});
