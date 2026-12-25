<?php

use App\Core\Plugins\PluginManager;
use App\Enums\PluginScope;
use App\Models\Project;
use App\Models\Record;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Plugins\Framework\FrameworkService;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->creator = User::factory()->create(['name' => 'سازنده رکورد']);
    $this->editor = User::factory()->create(['name' => 'ویرایشگر دوم']);
    $this->team = Team::factory()->create();

    $this->team->members()->attach($this->creator->id, ['role' => 'owner']);
    $this->team->members()->attach($this->editor->id, ['role' => 'admin']);

    $this->creator->update(['current_team_id' => $this->team->id]);
    $this->creator->refresh();
    $this->editor->update(['current_team_id' => $this->team->id]);
    $this->editor->refresh();

    $this->project = Project::create([
        'team_id' => $this->team->id,
        'name' => 'پروژه تاریخچه',
    ]);
});

it('logs the creator automatically and shows it in the single record page', function () {
    $this->actingAs($this->creator);

    $record = Record::create(['title' => 'رکورد اول', 'note' => 'یادداشت سازنده']);
    $record->projects()->attach($this->project->id);
    $record->syncValues(['name' => 'علی']);

    $history = $record->histories()->sole();

    expect($history->action)->toBe('created')
        ->and($history->user_id)->toBe($this->creator->id)
        ->and($history->user_name)->toBe('سازنده رکورد')
        ->and($history->changes['title']['new'])->toBe('رکورد اول');

    $this->get(route('projects.records.show', [
        'current_team' => $this->team,
        'project' => $this->project,
        'record' => $record,
    ]))
        ->assertOk()
        ->assertSee('تاریخچه تغییرات')
        ->assertSee('سازنده رکورد')
        ->assertSee('سازنده')
        ->assertSee('data-test="record-history-item"', false)
        ->assertSee('data-history-action="created"', false);
});

it('records each edit with the editor, timestamp and changed fields', function () {
    $this->actingAs($this->creator);

    $record = Record::create(['title' => 'عنوان قبلی', 'note' => 'یادداشت قبلی']);
    $record->projects()->attach($this->project->id);
    $record->syncValues(['name' => 'علی']);

    $this->actingAs($this->editor);

    Livewire::test('pages::projects.records.edit', [
        'project' => $this->project,
        'record' => $record,
    ])
        ->set('title', 'عنوان جدید')
        ->set('note', 'یادداشت جدید')
        ->set('rows', [
            ['key' => 'name', 'value' => 'رضا', 'type' => 'string'],
            ['key' => 'city', 'value' => 'تهران', 'type' => 'string'],
        ])
        ->call('save')
        ->assertHasNoErrors();

    $updated = $record->histories()->where('action', 'updated')->sole();

    expect($updated->user_id)->toBe($this->editor->id)
        ->and($updated->user_name)->toBe('ویرایشگر دوم')
        ->and($updated->created_at)->not->toBeNull()
        ->and($updated->changes['title'])->toBe(['old' => 'عنوان قبلی', 'new' => 'عنوان جدید'])
        ->and($updated->changes['note'])->toBe(['old' => 'یادداشت قبلی', 'new' => 'یادداشت جدید'])
        ->and($updated->changes['data.name'])->toBe(['old' => 'علی', 'new' => 'رضا'])
        ->and($updated->changes['data.city'])->toBe(['old' => null, 'new' => 'تهران']);

    $this->get(route('projects.records.show', [
        'current_team' => $this->team,
        'project' => $this->project,
        'record' => $record,
    ]))
        ->assertOk()
        ->assertSeeInOrder(['سازنده رکورد', 'ویرایشگر دوم'])
        ->assertSee('عنوان قبلی')
        ->assertSee('عنوان جدید')
        ->assertSee('علی')
        ->assertSee('رضا');
});

it('records bulk edits with the acting user and changed values', function () {
    $this->actingAs($this->creator);

    $record = Record::create(['title' => 'رکورد گروهی']);
    $record->projects()->attach($this->project->id);
    $record->syncValues(['name' => 'قبلی', 'status' => 'باز']);

    $this->actingAs($this->editor);

    Livewire::test('pages::projects.records.index', ['project' => $this->project])
        ->set('selectedRecords', [(string) $record->id])
        ->set('bulkEditRows', [
            ['key' => 'name', 'value' => '', 'type' => 'string'],
            ['key' => 'status', 'value' => 'بسته', 'type' => 'string'],
        ])
        ->call('applyBulkEdit');

    $history = $record->histories()->where('action', 'bulk_updated')->sole();

    expect($history->user_id)->toBe($this->editor->id)
        ->and($history->changes['data.name'])->toBe(['old' => 'قبلی', 'new' => null])
        ->and($history->changes['data.status'])->toBe(['old' => 'باز', 'new' => 'بسته']);
});

it('records framework apply changes under the acting user', function () {
    $this->actingAs($this->creator);

    $record = Record::create(['title' => 'رکورد چهارچوب']);
    $record->projects()->attach($this->project->id);

    $this->actingAs($this->editor);

    $manager = app(PluginManager::class);
    $manager->sync();
    $manager->activate(
        'framework',
        PluginScope::Global,
        null,
        [],
        ['frameworks.read', 'frameworks.write', 'frameworks.apply'],
    );

    $service = app(FrameworkService::class);
    $service->createTemplate([
        'name' => 'قالب تاریخچه',
        'fields' => [
            ['key' => 'name', 'label' => 'نام', 'type' => 'string', 'required' => true],
        ],
    ]);

    $template = $service->listTemplates()[0];

    $service->applyToRecord($record, $template, ['name' => 'سارا']);

    $history = $record->histories()->where('action', 'framework_applied')->sole();

    expect($history->user_id)->toBe($this->editor->id)
        ->and($history->user_name)->toBe('ویرایشگر دوم')
        ->and($history->changes['data.name'])->toBe(['old' => null, 'new' => 'سارا']);
});

it('falls back to the record creator for legacy records without history rows', function () {
    $this->actingAs($this->creator);

    $record = Record::create(['title' => 'رکورد قدیمی', 'created_by' => $this->creator->id]);
    $record->projects()->attach($this->project->id);
    $record->histories()->delete();

    $this->get(route('projects.records.show', [
        'current_team' => $this->team,
        'project' => $this->project,
        'record' => $record,
    ]))
        ->assertOk()
        ->assertSee('تاریخچه تغییرات')
        ->assertSee('data-test="record-history-creator"', false)
        ->assertSee('سازنده رکورد')
        ->assertDontSee('data-test="record-history-item"', false);
});
