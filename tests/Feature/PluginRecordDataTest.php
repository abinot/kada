<?php

use App\Core\Plugins\PluginManager;
use App\Core\Plugins\PluginRecordData;
use App\Enums\PluginScope;
use App\Models\Project;
use App\Models\Record;
use App\Models\RecordValue;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Plugins\Reminder\ReminderService;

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

it('adds only plugin_slug to record_values for plugin storage and defines no per-plugin tables', function () {
    expect(Schema::getColumnListing('record_values'))->toEqualCanonicalizing([
        'id',
        'record_id',
        'parent_id',
        'key',
        'label',
        'value_type',
        'value_string',
        'value_text',
        'value_number',
        'value_date',
        'value_boolean',
        'attachment_token',
        'sort_order',
        'kind',
        'plugin_slug',
        'created_at',
        'updated_at',
    ])->and(Schema::hasTable('reminders'))->toBeFalse()
        ->and(Schema::hasTable('framework_templates'))->toBeFalse()
        ->and(Schema::hasTable('plugin_records'))->toBeFalse()
        ->and(Schema::hasTable('automation_rules'))->toBeFalse()
        ->and(Schema::hasTable('reports'))->toBeFalse()
        ->and(Schema::hasTable('connector_requests'))->toBeFalse()
        ->and(Schema::hasTable('plugin_notifications'))->toBeFalse();
});

it('stores plugin data in shared record_values with plugin attribution and keeps core data separate', function () {
    $record = Record::create(['title' => 'رکورد']);
    $record->syncValues(['due_at' => 'core-value', 'name' => 'علی']);

    $data = app(PluginRecordData::class);
    $data->set($record, 'reminder', 'due_at', '2026-12-25 09:30:00', 'datetime');
    $data->set($record, 'other', 'due_at', 'other-value');

    expect(Schema::hasColumn('record_values', 'plugin_slug'))->toBeTrue()
        ->and($record->fresh()->getValue('due_at'))->toBe('core-value')
        ->and($record->fresh()->getValue('name'))->toBe('علی')
        ->and($data->get($record, 'reminder', 'due_at'))->not->toBeNull()
        ->and($data->get($record, 'other', 'due_at'))->toBe('other-value')
        ->and($data->get($record, 'reminder', 'missing', 'fallback'))->toBe('fallback')
        ->and($record->fresh()->data)->not->toHaveKey('other');

    $row = RecordValue::query()
        ->where('record_id', $record->id)
        ->where('plugin_slug', 'reminder')
        ->where('key', 'due_at')
        ->sole();

    expect($row->kind)->toBe('plugin')
        ->and($row->value_type)->toBe('datetime');
});

it('isolates plugin values and removes only the requested plugin key', function () {
    $record = Record::create(['title' => 'رکورد']);
    $record->syncValues(['name' => 'علی']);

    $data = app(PluginRecordData::class);
    $data->set($record, 'alpha', 'status', 'new');
    $data->set($record, 'alpha', 'flag', true);
    $data->set($record, 'beta', 'status', 'other');

    expect($data->all($record, 'alpha'))->toBe(['status' => 'new', 'flag' => true])
        ->and($data->all($record, 'beta'))->toBe(['status' => 'other']);

    expect($data->remove($record, 'alpha', 'status'))->toBeTrue()
        ->and($data->remove($record, 'alpha', 'status'))->toBeFalse()
        ->and($data->get($record, 'alpha', 'status', 'none'))->toBe('none')
        ->and($data->get($record, 'beta', 'status'))->toBe('other');

    expect($data->clear($record, 'alpha'))->toBe(1)
        ->and($data->all($record, 'alpha'))->toBe([])
        ->and($data->get($record, 'beta', 'status'))->toBe('other')
        ->and($record->fresh()->getValue('name'))->toBe('علی');
});

it('keeps plugin values out of project keys and core sync/remove operations', function () {
    $record = Record::create(['title' => 'رکورد']);
    $record->projects()->attach($this->project->id);
    $record->syncValues(['name' => 'علی', 'due_at' => 'core-value']);

    $data = app(PluginRecordData::class);
    $data->set($record, 'reminder', 'due_at', 'plugin-value');
    $data->set($record, 'reminder', 'plugin_only_key', 'secret');

    expect($this->project->usedKeys())->not->toContain('plugin_only_key')
        ->and(array_keys($this->project->keyFrequency()))->not->toContain('plugin_only_key');

    $record->syncValues(['due_at' => 'updated-core']);
    $record->removeValue('name');

    expect($record->fresh()->getValue('due_at'))->toBe('updated-core')
        ->and($record->fresh()->getValue('name'))->toBeNull()
        ->and($data->get($record, 'reminder', 'due_at'))->toBe('plugin-value')
        ->and($data->get($record, 'reminder', 'plugin_only_key'))->toBe('secret');
});

it('runs the reminder plugin on shared record_values without a dedicated table and enforces permissions', function () {
    $record = Record::create(['title' => 'رکورد']);
    $manager = app(PluginManager::class);
    $manager->sync();

    expect(Schema::hasTable('reminders'))->toBeFalse();

    $manager->activate('reminder', PluginScope::Record, $record->id, [], ['records.read', 'reminders.write']);

    $service = app(ReminderService::class);
    $reminder = $service->schedule($record, 'تماس با مشتری', '2026-12-25 09:30:00');

    expect($reminder['message'])->toBe('تماس با مشتری')
        ->and($reminder['status'])->toBe('pending')
        ->and($reminder['due_at']->format('Y-m-d H:i'))->toBe('2026-12-25 09:30')
        ->and(RecordValue::query()->where('record_id', $record->id)->where('plugin_slug', 'reminder')->count())->toBe(4)
        ->and($record->fresh()->data)->toBe([])
        ->and(Schema::hasTable('reminders'))->toBeFalse();

    $completed = $service->complete($record);

    expect($completed['status'])->toBe('done')
        ->and($service->clear($record))->toBe(4)
        ->and($service->getReminder($record)['message'])->toBeNull();

    $blocked = Record::create(['title' => 'بدون اجازه']);
    $manager->activate('reminder', PluginScope::Record, $blocked->id, [], ['records.read']);

    expect(fn () => $service->schedule($blocked, 'بدون مجوز', now()))
        ->toThrow(RuntimeException::class);
});
