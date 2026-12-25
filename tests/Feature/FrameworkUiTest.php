<?php

use App\Core\Plugins\PluginManager;
use App\Core\Plugins\PluginRecordData;
use App\Enums\PluginScope;
use App\Models\Project;
use App\Models\Record;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Plugins\Framework\FrameworkService;
use Plugins\Framework\Livewire\RecordForm;
use Plugins\Framework\Livewire\TemplateManager;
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
        'name' => 'پروژه رابط چهارچوب',
    ]);

    $this->actingAs($this->user);
});

it('renders framework pages and blocks unrelated teams', function () {
    $this->get(route('framework.templates', ['current_team' => $this->team]))
        ->assertOk()
        ->assertSee('چهارچوب‌ها');

    $this->get(route('framework.records.create', [
        'current_team' => $this->team,
        'project' => $this->project,
    ]))
        ->assertOk()
        ->assertSee('ثبت رکورد با چهارچوب');

    $other = Team::factory()->create();
    $otherProject = Project::create([
        'team_id' => $other->id,
        'name' => 'پروژه بیگانه',
    ]);

    $this->get(route('framework.records.create', [
        'current_team' => $other,
        'project' => $otherProject,
    ]))->assertForbidden();
});

it('creates edits and deletes a team framework through the manager component', function () {
    Livewire::test(TemplateManager::class)
        ->set('name', 'پیگیری تماس')
        ->set('description', 'ثبت سریع تماس‌ها')
        ->set('mode', 'strict')
        ->set('fields', [[
            'key' => 'name',
            'label' => 'نام',
            'type' => 'string',
            'required' => true,
            'pattern' => '',
            'allowed' => '',
            'min' => '',
            'max' => '',
            'min_length' => '',
            'max_length' => '',
        ]])
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('formError', '');

    $service = app(FrameworkService::class);
    $templates = $service->listTemplates(PluginScope::Team, $this->team->id);

    expect($templates)->toHaveCount(1)
        ->and($templates[0]['name'])->toBe('پیگیری تماس')
        ->and($templates[0]['mode'])->toBe('strict')
        ->and($templates[0]['fields'][0]['key'])->toBe('name');

    $id = $templates[0]['id'];

    Livewire::test(TemplateManager::class)
        ->call('edit', $id)
        ->assertSet('name', 'پیگیری تماس')
        ->set('name', 'پیگیری تماس به‌روز')
        ->call('save')
        ->assertHasNoErrors();

    expect($service->getTemplate($id, PluginScope::Team, $this->team->id)['name'])
        ->toBe('پیگیری تماس به‌روز');

    Livewire::test(TemplateManager::class)
        ->call('confirmDelete', $id)
        ->assertSet('showDeleteModal', true)
        ->call('deleteTemplate');

    expect($service->listTemplates(PluginScope::Team, $this->team->id))->toBe([]);
});

it('creates a typed record from the framework form with suggestions and validation', function () {
    $manager = app(PluginManager::class);
    $manager->sync();
    $manager->activate(
        'framework',
        PluginScope::Team,
        $this->team->id,
        [],
        ['frameworks.read', 'frameworks.write', 'frameworks.apply'],
    );

    $template = app(FrameworkService::class)->createTemplate([
        'name' => 'کارها',
        'mode' => 'strict',
        'fields' => [
            ['key' => 'name', 'label' => 'نام', 'type' => 'string', 'required' => true],
            ['key' => 'due', 'label' => 'موعد', 'type' => 'date'],
            ['key' => 'done', 'label' => 'انجام شد', 'type' => 'boolean'],
            ['key' => 'status', 'label' => 'وضعیت', 'type' => 'string', 'allowed' => ['new', 'done']],
        ],
    ], PluginScope::Team, $this->team->id);

    $existing = app(FrameworkService::class)->createRecord(
        $template,
        ['name' => 'علی', 'status' => 'new', 'done' => false],
        ['title' => 'رکورد قبلی'],
        $this->project,
        PluginScope::Team,
        $this->team->id,
    );

    $component = Livewire::test(RecordForm::class, ['project' => $this->project])
        ->assertSet('templateId', $template['id'])
        ->assertSee('پیشنهاد')
        ->assertSee('علی')
        ->set('values.name', 'حسن')
        ->set('values.due', '2026-12-25')
        ->set('values.done', true)
        ->set('values.status', 'done')
        ->call('fillValue', 'name', 'علی')
        ->assertSet('values.name', 'علی')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('formError', '');

    $record = Record::query()->whereNull('title')->latest('id')->first();

    expect($record)->not->toBeNull()
        ->and($record->getValue('name'))->toBe('علی')
        ->and($record->getValue('due')->format('Y-m-d'))->toBe('2026-12-25')
        ->and($record->getValue('done'))->toBeTrue()
        ->and($record->getValue('status'))->toBe('done')
        ->and($record->projects()->where('projects.id', $this->project->id)->exists())->toBeTrue()
        ->and(Record::query()->whereKey($existing->id)->exists())->toBeTrue();

    Livewire::test(RecordForm::class, ['project' => $this->project])
        ->set('values.name', '')
        ->call('save')
        ->assertHasErrors(['values.name']);

    Livewire::test(RecordForm::class, ['project' => $this->project])
        ->set('values.name', 'سعید')
        ->set('values.status', 'invalid')
        ->call('save')
        ->assertHasErrors(['values.status']);

    expect(Record::query()->whereNull('title')->count())->toBe(1)
        ->and(Record::query()->whereNull('title')->sole()->getValue('name'))->toBe('علی');
});

it('auto activates team framework only for team admins and respects permissions', function () {
    $member = User::factory()->create();
    $this->team->members()->attach($member->id, ['role' => 'member']);
    $member->update(['current_team_id' => $this->team->id]);
    $member->refresh();

    $this->actingAs($member);

    $this->get(route('framework.templates', ['current_team' => $this->team]))
        ->assertOk()
        ->assertSee('افزونه چهارچوب برای این تیم فعال نیست');

    expect(app(PluginManager::class)->activationFor(
        'framework',
        PluginScope::Team,
        $this->team->id,
    ))->toBeNull();
});

it('edits a templated record with prefill, optional clearing, validation and preservation of other data', function () {
    $manager = app(PluginManager::class);
    $manager->sync();
    $manager->activate(
        'framework',
        PluginScope::Team,
        $this->team->id,
        [],
        ['frameworks.read', 'frameworks.write', 'frameworks.apply'],
    );

    $service = app(FrameworkService::class);
    $template = $service->createTemplate([
        'name' => 'ویرایش کارها',
        'mode' => 'strict',
        'fields' => [
            ['key' => 'name', 'label' => 'نام', 'type' => 'string', 'required' => true],
            ['key' => 'due', 'label' => 'موعد', 'type' => 'date'],
            ['key' => 'done', 'label' => 'انجام شد', 'type' => 'boolean'],
            ['key' => 'status', 'label' => 'وضعیت', 'type' => 'string', 'allowed' => ['new', 'done']],
        ],
    ], PluginScope::Team, $this->team->id);

    $record = $service->createRecord(
        $template,
        ['name' => 'علی', 'due' => '2026-12-25', 'done' => false, 'status' => 'new'],
        ['title' => 'رکورد قابل ویرایش', 'note' => 'یادداشت اولیه'],
        $this->project,
        PluginScope::Team,
        $this->team->id,
    );

    $record->setValue('extra', 'داده دیگر');
    $pluginData = app(PluginRecordData::class);
    $pluginData->set($record, 'reminder', 'message', 'یادآور دیگر');

    $this->get(route('framework.records.edit', [
        'current_team' => $this->team,
        'project' => $this->project,
        'record' => $record,
    ]))
        ->assertOk()
        ->assertSee('ویرایش رکورد با چهارچوب');

    $component = Livewire::test(RecordForm::class, [
        'project' => $this->project,
        'record' => $record->fresh(),
    ])
        ->assertSet('templateId', $template['id'])
        ->assertSet('title', 'رکورد قابل ویرایش')
        ->assertSet('note', 'یادداشت اولیه')
        ->assertSet('values.name', 'علی')
        ->assertSet('values.due', '2026-12-25')
        ->assertSet('values.done', false)
        ->assertSet('values.status', 'new');

    $component
        ->set('title', 'عنوان به‌روز')
        ->set('values.name', 'حسن')
        ->set('values.due', '')
        ->set('values.done', true)
        ->set('values.status', 'done')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('formError', '');

    $fresh = $record->fresh();

    expect($fresh->title)->toBe('عنوان به‌روز')
        ->and($fresh->getValue('name'))->toBe('حسن')
        ->and($fresh->getValue('due'))->toBeNull()
        ->and($fresh->getValue('done'))->toBeTrue()
        ->and($fresh->getValue('status'))->toBe('done')
        ->and($fresh->getValue('extra'))->toBe('داده دیگر')
        ->and($pluginData->get($fresh, 'reminder', 'message'))->toBe('یادآور دیگر')
        ->and($pluginData->get($fresh, 'framework', '__applied_template'))->toBe($template['uuid']);

    Livewire::test(RecordForm::class, [
        'project' => $this->project,
        'record' => $fresh,
    ])
        ->set('values.name', '')
        ->call('save')
        ->assertHasErrors(['values.name']);

    expect($fresh->fresh()->getValue('name'))->toBe('حسن');

    Livewire::test(RecordForm::class, [
        'project' => $this->project,
        'record' => $fresh,
    ])
        ->set('values.due', '2026-02-30')
        ->call('save')
        ->assertHasErrors(['values.due']);

    expect($fresh->fresh()->getValue('name'))->toBe('حسن');
});

it('applies an automatic framework reminder schedule when saving a templated record', function () {
    $manager = app(PluginManager::class);
    $manager->sync();
    $manager->activate(
        'framework',
        PluginScope::Team,
        $this->team->id,
        [],
        ['frameworks.read', 'frameworks.write', 'frameworks.apply'],
    );

    $template = app(FrameworkService::class)->createTemplate([
        'name' => 'کارهای دارای یادآور',
        'mode' => 'strict',
        'fields' => [
            ['key' => 'name', 'label' => 'نام', 'type' => 'string', 'required' => true],
            ['key' => 'due', 'label' => 'موعد', 'type' => 'date', 'required' => true],
        ],
        'reminder' => [
            'enabled' => true,
            'due_field' => 'due',
            'days_before' => 2,
            'interval_days' => 1,
            'message' => 'پیگیری پیش از سررسید',
            'show_me' => true,
        ],
    ], PluginScope::Team, $this->team->id);

    Livewire::test(RecordForm::class, ['project' => $this->project])
        ->assertSet('templateId', $template['id'])
        ->set('values.name', 'مینا')
        ->set('values.due', '2026-12-25')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('formError', '');

    $record = Record::query()->whereNull('title')->latest('id')->first();

    expect($record)->not->toBeNull();

    $reminder = app(ReminderService::class)->getReminder($record);

    expect($reminder['message'])->toBe('پیگیری پیش از سررسید')
        ->and($reminder['due_at']->format('Y-m-d'))->toBe('2026-12-25')
        ->and($reminder['status'])->toBe('pending')
        ->and($reminder['pre_notify'])->toMatchArray([
            'enabled' => true,
            'start' => '2026-12-23',
            'end' => '2026-12-25',
            'interval' => 1,
        ])
        ->and($reminder['preview_dates'])->toBe([
            '2026-12-23',
            '2026-12-24',
            '2026-12-25',
        ]);
});

it('saves the automatic framework reminder config and re-applies it when editing a templated record', function () {
    $manager = app(PluginManager::class);
    $manager->sync();
    $manager->activate(
        'framework',
        PluginScope::Team,
        $this->team->id,
        [],
        ['frameworks.read', 'frameworks.write', 'frameworks.apply'],
    );

    Livewire::test(TemplateManager::class)
        ->set('name', 'پیگیری با یادآور خودکار')
        ->set('mode', 'strict')
        ->set('fields', [[
            'key' => 'due',
            'label' => 'موعد',
            'type' => 'date',
            'required' => true,
            'pattern' => '',
            'allowed' => '',
            'min' => '',
            'max' => '',
            'min_length' => '',
            'max_length' => '',
        ]])
        ->set('reminderEnabled', true)
        ->set('reminderDueField', 'due')
        ->set('reminderDaysBefore', 3)
        ->set('reminderIntervalDays', 2)
        ->set('reminderMessage', 'پیگیری ویرایش‌شده')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('formError', '');

    $template = app(FrameworkService::class)->listTemplates(PluginScope::Team, $this->team->id)[0];

    expect($template['reminder'])->toBe([
        'enabled' => true,
        'due_field' => 'due',
        'days_before' => 3,
        'interval_days' => 2,
        'message' => 'پیگیری ویرایش‌شده',
        'show_me' => true,
    ]);

    $record = app(FrameworkService::class)->createRecord(
        $template,
        ['due' => '2027-01-10'],
        ['title' => 'رکورد ویرایشی'],
        $this->project,
        PluginScope::Team,
        $this->team->id,
    );

    Livewire::test(RecordForm::class, [
        'project' => $this->project,
        'record' => $record,
    ])
        ->assertSet('templateId', $template['id'])
        ->set('values.due', '2027-01-20')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('formError', '');

    $reminder = app(ReminderService::class)->getReminder($record->fresh());

    expect($reminder['message'])->toBe('پیگیری ویرایش‌شده')
        ->and($reminder['due_at']->format('Y-m-d'))->toBe('2027-01-20')
        ->and($reminder['pre_notify'])->toMatchArray([
            'enabled' => true,
            'start' => '2027-01-17',
            'end' => '2027-01-20',
            'interval' => 2,
        ]);
});

it('rejects automatic framework reminder configurations with invalid due fields', function () {
    $manager = app(PluginManager::class);
    $manager->sync();
    $manager->activate(
        'framework',
        PluginScope::Team,
        $this->team->id,
        [],
        ['frameworks.read', 'frameworks.write', 'frameworks.apply'],
    );

    expect(fn () => app(FrameworkService::class)->createTemplate([
        'name' => 'بدون فیلد سررسید',
        'fields' => [
            ['key' => 'name', 'label' => 'نام', 'type' => 'string'],
        ],
        'reminder' => [
            'enabled' => true,
            'due_field' => 'missing',
        ],
    ], PluginScope::Team, $this->team->id))->toThrow(InvalidArgumentException::class);

    expect(fn () => app(FrameworkService::class)->createTemplate([
        'name' => 'سررسید غیرتاریخی',
        'fields' => [
            ['key' => 'name', 'label' => 'نام', 'type' => 'string'],
        ],
        'reminder' => [
            'enabled' => true,
            'due_field' => 'name',
        ],
    ], PluginScope::Team, $this->team->id))->toThrow(InvalidArgumentException::class);
});

it('shows framework entry links on project and record pages', function () {
    $record = Record::create(['title' => 'رکورد لینک']);
    $record->projects()->attach($this->project->id);

    $this->get(route('projects.show', [
        'current_team' => $this->team,
        'project' => $this->project,
    ]))
        ->assertOk()
        ->assertSee('ثبت با چهارچوب')
        ->assertSee('چهارچوب‌ها');

    $this->get(route('projects.records.show', [
        'current_team' => $this->team,
        'project' => $this->project,
        'record' => $record,
    ]))
        ->assertOk()
        ->assertSee('ویرایش با چهارچوب');

    $this->get(route('projects.records.edit', [
        'current_team' => $this->team,
        'project' => $this->project,
        'record' => $record,
    ]))
        ->assertOk()
        ->assertSee('ویرایش با چهارچوب');
});
