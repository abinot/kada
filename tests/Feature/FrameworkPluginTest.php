<?php

use App\Core\Plugins\PluginManager;
use App\Core\Plugins\PluginRecordData;
use App\Enums\PluginScope;
use App\Models\Plugin;
use App\Models\Project;
use App\Models\Record;
use App\Models\RecordValue;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Plugins\Framework\FrameworkService;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->team = Team::factory()->create();
    $this->team->members()->attach($this->user->id, ['role' => 'owner']);
    $this->user->update(['current_team_id' => $this->team->id]);
    $this->user->refresh();
    $this->actingAs($this->user);

    $this->project = Project::create([
        'team_id' => $this->team->id,
        'name' => 'پروژه چهارچوب',
    ]);

    $this->manager = app(PluginManager::class);
    $this->manager->sync();
    $this->manager->activate(
        'framework',
        PluginScope::Global,
        null,
        [],
        ['frameworks.read', 'frameworks.write', 'frameworks.apply'],
    );

    $this->service = app(FrameworkService::class);
});

it('registers the framework plugin and stores template definitions in shared record_values without a dedicated table', function () {
    $plugin = Plugin::query()->where('slug', 'framework')->sole();

    expect($plugin->name)->toBe('چهارچوب')
        ->and($plugin->type->value)->toBe('plugin')
        ->and($plugin->path)->toBe(base_path('plugins/framework'))
        ->and($plugin->manifest['requires']['plugins'])->toBe(['theme'])
        ->and($plugin->manifest['permissions'])->toContain('frameworks.apply')
        ->and($plugin->manifest['scopes'])->toContain('template')
        ->and(class_exists('Plugins\\Framework\\Main'))->toBeTrue()
        ->and(class_exists(FrameworkService::class))->toBeTrue()
        ->and(Schema::hasTable('framework_templates'))->toBeFalse()
        ->and(Schema::hasTable('templates'))->toBeFalse();

    $template = $this->service->createTemplate([
        'name' => 'نمونه کارمندان',
        'description' => 'ثبت کارهای کارکنان',
        'fields' => [
            ['key' => 'name', 'label' => 'نام', 'type' => 'string', 'required' => true],
        ],
    ]);

    $anchor = Record::findOrFail($template['id']);

    expect($anchor->uuid)->toBe($template['uuid'])
        ->and($anchor->title)->toBe('نمونه کارمندان')
        ->and($template['mode'])->toBe('loose')
        ->and($template['scope_type'])->toBe('global')
        ->and($template['fields'][0]['label'])->toBe('نام')
        ->and(RecordValue::query()->where('plugin_slug', 'framework')->where('record_id', $anchor->id)->pluck('key')->all())
        ->toContain('__kind', '__definition', '__scope_type', '__scope_id')
        ->and($anchor->values()->count())->toBe(0);
});

it('validates strict ordinary frameworks and casts typed values correctly', function () {
    $this->service->createTemplate([
        'name' => 'اقساط مشتریان',
        'mode' => 'strict',
        'fields' => [
            ['key' => 'name', 'label' => 'نام', 'type' => 'string', 'required' => true],
            ['key' => 'phone', 'label' => 'تلفن ثابت', 'type' => 'string', 'required' => true, 'pattern' => '^77\\d{8}$'],
            ['key' => 'count', 'label' => 'تعداد', 'type' => 'integer', 'min' => 1, 'max' => 10],
            ['key' => 'price', 'label' => 'مبلغ', 'type' => 'decimal'],
            ['key' => 'active', 'label' => 'فعال', 'type' => 'boolean', 'required' => true],
            ['key' => 'birth', 'label' => 'تاریخ تولد', 'type' => 'date'],
            ['key' => 'at', 'label' => 'زمان', 'type' => 'datetime'],
            ['key' => 'status', 'label' => 'وضعیت', 'type' => 'string', 'allowed' => ['new', 'done']],
            ['key' => 'note', 'label' => 'یادداشت', 'type' => 'text', 'max_length' => 20],
            ['key' => 'meta', 'label' => 'اطلاعات', 'type' => 'json'],
            ['key' => 'zip', 'label' => 'کد پستی', 'type' => 'string', 'max_length' => 10],
        ],
    ]);

    $template = $this->service->listTemplates()[0];

    expect($this->service->validateData($template, [
        'name' => 'علی',
        'phone' => '7712345678',
        'count' => '3',
        'price' => '1500.75',
        'active' => 'false',
        'birth' => '2026-02-28',
        'at' => '2026-12-24 15:30:00',
        'status' => 'new',
        'note' => 'یادداشت',
        'meta' => ['a' => 1],
        'zip' => '1234567890',
    ]))->toMatchArray([
        'count' => ['value' => 3, 'type' => 'integer'],
        'price' => ['value' => 1500.75, 'type' => 'decimal'],
        'active' => ['value' => false, 'type' => 'boolean'],
        'birth' => ['value' => '2026-02-28', 'type' => 'date'],
        'meta' => ['value' => ['a' => 1], 'type' => 'json'],
    ]);

    expect(fn () => $this->service->validateData($template, [
        'name' => 'علی',
        'phone' => '0912',
        'count' => 0,
        'active' => 'false',
        'birth' => '2026-02-30',
        'status' => 'other',
        'note' => str_repeat('x', 21),
        'meta' => '{bad',
        'unknown' => 'x',
        'zip' => '12345678901',
    ]))->toThrow(ValidationException::class);

    try {
        $this->service->validateData($template, [
            'name' => 'علی',
            'phone' => '0912',
            'count' => 0,
            'active' => 'maybe',
            'birth' => '2026-02-30',
            'status' => 'other',
            'note' => str_repeat('x', 21),
            'meta' => '{bad',
            'unknown' => 'x',
            'zip' => '12345678901',
        ]);
    } catch (ValidationException $exception) {
        $errors = $exception->errors();

        expect($errors)->toHaveKeys([
            'phone', 'count', 'active', 'birth', 'status', 'note', 'meta', 'unknown', 'zip',
        ]);
    }

    expect(fn () => $this->service->validateData($template, [
        'name' => 'علی',
        'phone' => '7712345678',
        'active' => false,
    ]))->not->toThrow(ValidationException::class);
});

it('rejects invalid framework definitions and supports loose free fields', function () {
    expect(fn () => $this->service->createTemplate(['name' => 'بد', 'mode' => 'other']))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->service->createTemplate([
            'name' => 'تکراری',
            'fields' => [
                ['key' => 'name', 'type' => 'string'],
                ['key' => 'name', 'type' => 'string'],
            ],
        ]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->service->createTemplate([
            'name' => 'الگوی بد',
            'fields' => [
                ['key' => 'phone', 'type' => 'string', 'pattern' => '['],
            ],
        ]))->toThrow(InvalidArgumentException::class);

    $loose = $this->service->createTemplate([
        'name' => 'فهرست مشتریان',
        'mode' => 'loose',
        'fields' => [
            ['key' => 'phone', 'label' => 'تلفن ثابت', 'type' => 'string', 'pattern' => '^77\\d{8}$'],
            ['key' => 'national_code', 'type' => 'string'],
        ],
    ]);

    $validated = $this->service->validateData($loose, [
        'phone' => '7712345678',
        'mood' => 'happy',
    ]);

    expect($validated)->toHaveKey('phone')
        ->and($validated)->toHaveKey('mood')
        ->and($validated['mood'])->toBe(['value' => 'happy', 'type' => 'auto'])
        ->and($validated)->not->toHaveKey('national_code');

    expect(fn () => $this->service->validateData($loose, [
        'phone' => '09120000000',
        'mood' => 'happy',
    ]))->toThrow(ValidationException::class);

    expect(fn () => $this->service->validateData($loose, [
        'phone' => '7712345678',
        '__secret' => 'x',
    ]))->toThrow(ValidationException::class);
});

it('creates typed records with templates and keeps core data separate from framework metadata', function () {
    $template = $this->service->createTemplate([
        'name' => 'کارها',
        'mode' => 'strict',
        'fields' => [
            ['key' => 'name', 'label' => 'نام', 'type' => 'string', 'required' => true],
            ['key' => 'due', 'label' => 'موعد', 'type' => 'date'],
            ['key' => 'done', 'label' => 'انجام شد', 'type' => 'boolean'],
            ['key' => 'meta', 'label' => 'اطلاعات', 'type' => 'json'],
        ],
    ]);

    $record = $this->service->createRecord(
        $template,
        ['name' => 'علی', 'due' => '2026-12-25', 'done' => true, 'meta' => ['a' => 1]],
        ['title' => 'کار علی', 'note' => 'یادداشت'],
        $this->project,
    );

    $fresh = $record->fresh();

    expect($fresh->title)->toBe('کار علی')
        ->and($fresh->note)->toBe('یادداشت')
        ->and($fresh->projects()->pluck('projects.id')->all())->toBe([$this->project->id])
        ->and($fresh->getValue('name'))->toBe('علی')
        ->and($fresh->getValue('due')->format('Y-m-d'))->toBe('2026-12-25')
        ->and($fresh->getValue('done'))->toBeTrue()
        ->and($fresh->getValue('meta'))->toBe('{"a":1}')
        ->and($fresh->values()->pluck('key')->all())->toContain('name', 'due', 'done', 'meta')
        ->and($fresh->data)->not->toHaveKey('__applied_template')
        ->and(app(PluginRecordData::class)->get($fresh, 'framework', '__applied_template'))->toBe($template['uuid'])
        ->and($this->project->usedKeys())->not->toContain('__applied_template');

    expect(fn () => $this->service->createRecord($template, ['name' => '']))
        ->toThrow(ValidationException::class);

    expect(Record::query()->where('title', 'کارها')->count())->toBe(1);
});

it('applies a template to an existing record without touching other core or plugin data', function () {
    $template = $this->service->createTemplate([
        'name' => 'کارها',
        'mode' => 'loose',
        'fields' => [
            ['key' => 'name', 'type' => 'string', 'required' => true],
            ['key' => 'done', 'type' => 'boolean'],
        ],
    ]);

    $record = Record::create(['title' => 'رکورد موجود']);
    $record->syncValues(['name' => 'قبلی', 'extra' => 'بماند']);
    app(PluginRecordData::class)->set($record, 'reminder', 'message', 'یادآور');

    $this->service->applyToRecord($record, $template, ['name' => 'علی', 'done' => '1', 'mood' => 'خوب']);

    $fresh = $record->fresh();

    expect($fresh->getValue('name'))->toBe('علی')
        ->and($fresh->getValue('done'))->toBeTrue()
        ->and($fresh->getValue('mood'))->toBe('خوب')
        ->and($fresh->getValue('extra'))->toBe('بماند')
        ->and(app(PluginRecordData::class)->get($fresh, 'reminder', 'message'))->toBe('یادآور')
        ->and($fresh->flatData)->not->toHaveKey('__applied_template');

    $this->service->applyToRecord($record, $template, ['name' => 'حسن']);

    expect($record->fresh()->getValue('name'))->toBe('حسن')
        ->and($record->fresh()->getValue('extra'))->toBe('بماند');
});

it('suggests top values per template key across records using the same framework', function () {
    $template = $this->service->createTemplate([
        'name' => 'کارها',
        'mode' => 'loose',
        'fields' => [
            ['key' => 'name', 'type' => 'string', 'required' => true],
            ['key' => 'status', 'type' => 'string', 'allowed' => ['new', 'done']],
            ['key' => 'due', 'type' => 'date'],
        ],
    ]);

    $other = $this->service->createTemplate([
        'name' => 'دیگر',
        'mode' => 'strict',
        'fields' => [['key' => 'name', 'type' => 'string']],
    ]);

    $this->service->createRecord($template, ['name' => 'علی', 'status' => 'new', 'due' => '2026-12-25'], [], $this->project);
    $this->service->createRecord($template, ['name' => 'علی', 'status' => 'new', 'due' => '2026-12-25'], [], $this->project);
    $this->service->createRecord($template, ['name' => 'حسن', 'status' => 'done', 'due' => '2026-12-26'], [], $this->project);
    $this->service->createRecord($other, ['name' => 'حسن'], [], $this->project);

    $fromTemplate = $this->service->createRecord($template, ['name' => 'علی', 'status' => 'new'], [], $this->project);
    $fromReminder = Record::create(['title' => 'رکورد دیگر']);
    $fromReminder->syncValues(['name' => 'حسن', 'status' => 'done']);
    app(PluginRecordData::class)->set($fromReminder, 'reminder', 'name', 'علی');

    $names = $this->service->suggestedValues($template, 'name', 5);
    $statuses = $this->service->suggestedValues($template, 'status', 5);
    $dues = $this->service->suggestedValues($template, 'due', 5);

    expect($names)->toBe([
        ['value' => 'علی', 'count' => 3],
        ['value' => 'حسن', 'count' => 1],
    ])
        ->and($statuses)->toBe([
            ['value' => 'new', 'count' => 3],
            ['value' => 'done', 'count' => 1],
        ])
        ->and($dues)->toBe([
            ['value' => '2026-12-25', 'count' => 2],
            ['value' => '2026-12-26', 'count' => 1],
        ])
        ->and($this->service->suggestedValues($template, 'name', 1))->toBe([
            ['value' => 'علی', 'count' => 3],
        ]);

    $countBefore = RecordValue::query()->count();
    $this->service->suggestedValues($template, 'name', 5);
    expect(RecordValue::query()->count())->toBe($countBefore);

    expect(fn () => $this->service->suggestedValues($other, 'missing', 5))
        ->toThrow(InvalidArgumentException::class);
});

it('enforces framework permissions and scope ownership', function () {
    $this->manager->deactivate('framework', PluginScope::Global);

    expect(fn () => $this->service->createTemplate(['name' => 'بدون مجوز', 'fields' => []]))
        ->toThrow(RuntimeException::class);

    $this->manager->activate('framework', PluginScope::Global, null, [], ['frameworks.read']);

    expect(fn () => $this->service->createTemplate(['name' => 'بدون نوشتن', 'fields' => []]))
        ->toThrow(RuntimeException::class);

    $this->manager->deactivate('framework', PluginScope::Global);
    $this->manager->activate('framework', PluginScope::Team, 7, [], ['frameworks.read', 'frameworks.write', 'frameworks.apply']);

    $teamTemplate = $this->service->createTemplate(
        ['name' => 'تیم هفت', 'fields' => [['key' => 'name', 'type' => 'string']]],
        PluginScope::Team,
        7,
    );

    expect($this->service->getTemplate($teamTemplate, PluginScope::Team, 7)['name'])->toBe('تیم هفت')
        ->and($this->service->listTemplates(PluginScope::Team, 7))->toHaveCount(1)
        ->and(fn () => $this->service->listTemplates(PluginScope::Global))
        ->toThrow(RuntimeException::class)
        ->and(fn () => $this->service->getTemplate($teamTemplate, PluginScope::Global))
        ->toThrow(RuntimeException::class)
        ->and(fn () => $this->service->getTemplate($teamTemplate, PluginScope::Team, 8))
        ->toThrow(RuntimeException::class)
        ->and(fn () => $this->service->updateTemplate(
            $teamTemplate,
            ['name' => 'دستکاری', 'fields' => []],
            PluginScope::Global,
        ))->toThrow(RuntimeException::class)
        ->and(fn () => $this->service->deleteTemplate($teamTemplate, PluginScope::Team, 8))
        ->toThrow(RuntimeException::class);

    $this->service->updateTemplate(
        $teamTemplate,
        ['name' => 'تیم هفت به‌روز', 'fields' => [['key' => 'title', 'type' => 'string']]],
        PluginScope::Team,
        7,
    );

    expect($this->service->getTemplate($teamTemplate, PluginScope::Team, 7)['name'])->toBe('تیم هفت به‌روز');

    $this->manager->activate('framework', PluginScope::Global, null, [], ['frameworks.read', 'frameworks.write', 'frameworks.apply']);

    $globalTemplate = $this->service->createTemplate(
        ['name' => 'سراسری', 'fields' => [['key' => 'name', 'type' => 'string']]],
        PluginScope::Global,
    );

    $this->manager->activate('framework', PluginScope::Team, 5, [], ['frameworks.read']);

    expect(fn () => $this->service->createTemplate(
        ['name' => 'تیم پنج', 'fields' => []],
        PluginScope::Team,
        5,
    ))->toThrow(RuntimeException::class)
        ->and($this->service->getTemplate($globalTemplate, PluginScope::Team, 5)['name'])->toBe('سراسری');

    $this->service->deleteTemplate($teamTemplate, PluginScope::Team, 7);

    expect($this->service->listTemplates(PluginScope::Team, 7))->toHaveCount(1)
        ->and($this->service->listTemplates(PluginScope::Team, 7)[0]['name'])->toBe('سراسری')
        ->and(Record::find($teamTemplate['id']))->toBeNull()
        ->and(RecordValue::query()->where('plugin_slug', 'framework')->where('record_id', $teamTemplate['id'])->count())->toBe(0);

    $this->manager->activate('framework', PluginScope::Global, null, [], ['frameworks.read']);

    expect(fn () => $this->service->createTemplate(
        ['name' => 'تیم پنج', 'fields' => []],
        PluginScope::Team,
        5,
    ))->toThrow(RuntimeException::class);
});
