<?php

use App\Core\Plugins\PluginHooks;
use App\Core\Plugins\PluginManager;
use App\Core\Plugins\PluginRecordData;
use App\Enums\PluginScope;
use App\Models\Project;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Plugins\Framework\FrameworkReminders;
use Plugins\Framework\FrameworkService;
use Plugins\Framework\Livewire\RecordForm;
use Plugins\Framework\Livewire\TemplateManager;
use Plugins\Reminder\ReminderService;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->actingAs($this->owner);
    $this->project = Project::factory()->for($this->owner->currentTeam)->create();
    $manager = app(PluginManager::class);
    $manager->sync();
    $manager->activate('framework', PluginScope::Global, null, [], ['frameworks.read', 'frameworks.write', 'frameworks.apply']);
    $this->framework = app(FrameworkService::class);
});

it('edits a Persian workflow with field conditions, independent reminders and a non-default initial state', function () {
    $component = Livewire::test(TemplateManager::class)
        ->set('name', 'قراردادها')
        ->set('statuses', ['پایان', 'باز'])
        ->set('initialStatus', 'باز')
        ->set('transitions', [[], ['پایان']])
        ->set('fields', [
            ['key' => 'start', 'type' => 'date'],
            ['key' => 'end', 'type' => 'datetime', 'visible_if' => ['field' => 'start', 'operator' => 'filled'], 'required_if' => ['field' => '__status', 'value' => 'پایان']],
        ])
        ->set('reminderEnabled', true)->set('reminderDueField', 'start')->set('reminderStatuses', ['باز'])
        ->call('addReminder')->set('additionalReminders.0.due_field', 'end')->set('additionalReminders.0.statuses', ['پایان'])
        ->set('additionalReminders.0.days_before', 0)->call('save')->assertSet('formError', '');

    $template = $this->framework->listTemplates(PluginScope::Team, $this->project->team_id)[0];
    $component->call('edit', $template['id'])->assertSet('initialStatus', 'باز')
        ->assertSet('transitions.1', ['پایان'])->assertSet('fields.1.visible_if.operator', 'filled')
        ->assertSet('fields.1.required_if.field', '__status')->assertSet('reminderStatuses', ['باز'])
        ->assertSet('additionalReminders.0.statuses', ['پایان'])->assertSet('additionalReminders.0.days_before', 0);
});

it('uses the same conditions on form and server and validates required, bounds, patterns and dates without casting invalid booleans', function () {
    $this->framework->createTemplate([
        'name' => 'فروش',
        'fields' => [
            ['key' => 'paid', 'label' => 'پرداخت شد', 'type' => 'boolean', 'required' => true],
            ['key' => 'amount', 'label' => 'مبلغ', 'type' => 'decimal', 'min' => 0, 'max' => 10],
            ['key' => 'receipt', 'label' => 'شماره رسید', 'regex' => '^A[0-9]+$', 'min' => 3, 'max' => 4,
                'visible_if' => ['field' => 'paid', 'value' => true], 'required_if' => ['field' => 'amount', 'value' => 0]],
            ['key' => 'details', 'required' => true, 'visible_if' => ['field' => 'receipt', 'operator' => 'filled']],
            ['key' => 'at', 'type' => 'datetime', 'min' => '2027-01-01T10:00', 'max' => '2027-02-01T10:00'],
        ],
    ]);

    $form = Livewire::test(RecordForm::class, ['project' => $this->project])
        ->assertDontSee('شماره رسید')->set('values.paid', 'invalid')->call('save')->assertHasErrors('values.paid')
        ->set('values.paid', '1')->set('values.amount', '0.00')->assertSee('شماره رسید *')
        ->call('save')->assertHasErrors('values.receipt')->assertSee('فیلد «شماره رسید» الزامی است.')
        ->set('values.receipt', 'B42')->set('values.amount', '-1')->set('values.at', '2027-02-30T11:00')
        ->call('save')->assertHasErrors(['values.receipt', 'values.amount', 'values.details', 'values.at'])
        ->assertSee('با الگوی مجاز مطابقت ندارد')
        ->set('values.receipt', 'A1234')->set('values.amount', '11')->set('values.at', '2027-02-01T10:01')
        ->call('save')->assertHasErrors(['values.receipt', 'values.amount', 'values.at'])->assertSee('نباید بیشتر از 4 کاراکتر باشد');

    expect($this->project->records()->count())->toBe(0);
    $form->set('values.paid', '0')->set('values.amount', '10')->set('values.at', '2027-01-01T10:00')
        ->set('values.receipt', 'A123')->set('values.details', 'پنهان')->call('save')->assertHasNoErrors();
    $record = $this->project->records()->sole();
    expect($record->getValue('paid'))->toBeFalse()->and($record->getValue('receipt'))->toBeNull()->and($record->getValue('details'))->toBeNull();
});

it('rejects skipped, stale and terminal transitions and never lets another template reset the state', function () {
    $template = $this->framework->createTemplate([
        'name' => 'پیگیری',
        'workflow' => ['statuses' => ['جدید', 'بررسی', 'پایان'], 'transitions' => ['جدید' => ['بررسی'], 'بررسی' => ['پایان']]],
        'fields' => [['key' => 'reason', 'label' => 'نتیجه', 'required_if' => ['field' => '__status', 'value' => 'پایان']]],
    ]);
    $other = $this->framework->createTemplate(['name' => 'آزاد']);
    $project = $this->project;

    Livewire::test(RecordForm::class, compact('project'))->assertSet('status', 'جدید')
        ->set('status', 'بررسی')->call('save')->assertHasErrors('status');
    expect($project->records()->count())->toBe(0);
    $record = $this->framework->createRecord($template, [], ['title' => 'عنوان'], $project);
    $form = Livewire::test(RecordForm::class, compact('project', 'record'))
        ->set('templateId', $other['id'])->assertSet('templateId', $template['id'])
        ->set('title', 'غیرمجاز')->set('status', 'پایان')->call('save')->assertHasErrors('status');
    expect($record->fresh()->title)->toBe('عنوان');
    $form->set('status', 'بررسی')->set('title', 'به‌روز')->call('save')->assertHasNoErrors()->assertSet('formError', '');
    expect($this->framework->status($record))->toBe('بررسی');
    expect($record->refresh()->title)->toBe('به‌روز');
    $stale = Livewire::test(RecordForm::class, compact('project', 'record'));
    Livewire::test(RecordForm::class, compact('project', 'record'))->set('status', 'پایان')->call('save')
        ->assertHasErrors('values.reason')->set('values.reason', 'انجام شد')->call('save')->assertHasNoErrors();
    $stale->set('title', 'نباید ذخیره شود')->call('save')->assertHasErrors('status');

    expect($this->framework->status($record))->toBe('پایان')
        ->and($record->fresh()->title)->toBe('به‌روز')
        ->and($record->getValue('__status'))->toBeNull()
        ->and(fn () => $this->framework->applyToRecord($record, $other, []))->toThrow(ValidationException::class);
    Livewire::test('record-discussion', compact('project', 'record'))->assertSee('تغییر وضعیت')->assertSee('پایان');
});

it('publishes one workflow event per transition even when only the status changes', function () {
    $template = $this->framework->createTemplate([
        'name' => 'پرداخت',
        'workflow' => ['statuses' => ['باز', 'بررسی', 'بسته'], 'transitions' => ['باز' => ['بررسی'], 'بررسی' => ['بسته']]],
    ]);
    $project = $this->project;
    $events = [];
    app(PluginHooks::class)->register('record.history', function (array $context) use (&$events): void {
        $events[] = $context['history']->action;
    });
    $record = $this->framework->createRecord($template, [], ['title' => 'درخواست'], $project);

    Livewire::test(RecordForm::class, compact('record', 'project'))
        ->set('status', 'بررسی')->call('save')->assertHasNoErrors();
    $this->framework->applyToRecord($record, $template, [], status: 'بسته', project: $project);

    expect($events)->toBe(['created', 'framework_applied', 'framework_applied'])
        ->and($record->histories()->where('action', 'framework_applied')->reorder('id')->get()->map(
            fn ($entry) => $entry->changes['تغییر وضعیت'],
        )->all())->toBe([['old' => 'باز', 'new' => 'بررسی'], ['old' => 'بررسی', 'new' => 'بسته']]);
});

it('refuses invalid workflow references before persisting a template', function (array $invalid) {
    expect(fn () => $this->framework->createTemplate(['name' => 'ناسازگار'] + $invalid))->toThrow(InvalidArgumentException::class);
    $this->assertDatabaseMissing('records', ['title' => 'ناسازگار']);
})->with([
    'unknown transition' => [['workflow' => ['statuses' => ['open'], 'transitions' => ['open' => ['missing']]]]],
    'unknown status in reminder' => [['fields' => [['key' => 'due', 'type' => 'date']], 'reminders' => [['due_field' => 'due', 'statuses' => ['closed']]]]],
    'invalid second deadline' => [['fields' => [['key' => 'due', 'type' => 'date']], 'reminders' => [['due_field' => 'due'], ['due_field' => 'absent']]]],
    'unknown condition' => [['fields' => [['key' => 'a', 'required_if' => ['field' => 'b', 'operator' => 'empty']]]]],
    'circular visibility' => [['fields' => [
        ['key' => 'a', 'visible_if' => ['field' => 'b', 'operator' => 'filled']],
        ['key' => 'b', 'visible_if' => ['field' => 'a', 'operator' => 'filled']],
    ]]],
]);

it('dispatches independent pre-alerts and final deadlines only once and cancels inactive statuses', function () {
    $this->travelTo('2027-01-01 08:59:00');
    $template = $this->framework->createTemplate([
        'name' => 'برنامه',
        'fields' => [['key' => 'start', 'type' => 'date'], ['key' => 'review', 'type' => 'datetime', 'label' => 'بازبینی'], ['key' => 'end', 'type' => 'date']],
        'workflow' => ['statuses' => ['باز', 'بسته'], 'transitions' => ['باز' => ['بسته']]],
        'reminders' => [
            ['due_field' => 'start', 'days_before' => 0, 'statuses' => ['باز']],
            ['due_field' => 'review', 'days_before' => 3, 'interval_days' => 2, 'message' => 'لطفاً بررسی کنید.', 'statuses' => ['باز']],
            ['due_field' => 'end', 'days_before' => 0, 'statuses' => ['باز']],
        ],
    ]);
    $record = $this->framework->createRecord($template, ['start' => '2027-01-02', 'review' => '2027-01-04T09:00', 'end' => '2027-01-05'], project: $this->project);
    $data = app(PluginRecordData::class);
    expect(app(ReminderService::class)->getReminder($record)['due_at']->toDateString())->toBe('2027-01-02');
    expect($data->get($record, 'framework', FrameworkReminders::NEXT)->toDateTimeString())->toBe('2027-01-01 09:00:00');
    $this->get(route('projects.records.show', [$this->project->team, $this->project, $record]))
        ->assertSee('وضعیت رکورد: باز')->assertSee('سررسیدهای تکمیلی')->assertSee('2027-01-01 09:00:00');
    $this->artisan('kada:framework:reminders')->assertSuccessful();
    $this->assertDatabaseCount('notifications', 0);

    $this->travel(1)->minute();
    $this->artisan('kada:framework:reminders')->assertSuccessful();
    $this->framework->applyToRecord($record, $template, []);
    $this->artisan('kada:framework:reminders')->assertSuccessful();
    $this->assertDatabaseCount('notifications', 1);
    expect($this->owner->notifications()->sole()->data['title'])->toContain('بازبینی');
    expect($data->get($record, 'framework', FrameworkReminders::NEXT)->toDateTimeString())->toBe('2027-01-03 09:00:00');

    $this->travel(2)->days();
    $this->artisan('kada:framework:reminders')->assertSuccessful();
    $this->travel(1)->day();
    $this->artisan('kada:framework:reminders')->assertSuccessful();
    $this->assertDatabaseCount('notifications', 3);
    $this->framework->applyToRecord($record, $template, [], status: 'بسته');
    expect($data->get($record, 'framework', FrameworkReminders::NEXT))->toBeNull()
        ->and($data->get($record, 'reminder', 'due_at'))->toBeNull();
    $this->travel(2)->days();
    $this->artisan('kada:framework:reminders')->assertSuccessful();
    $this->assertDatabaseCount('notifications', 3);
});

it('preserves manual reminders and drops secondary notifications when project access is revoked', function () {
    $this->travelTo('2027-01-01 10:00:00');
    $template = $this->framework->createTemplate([
        'name' => 'کارها',
        'fields' => [['key' => 'start', 'type' => 'date'], ['key' => 'end', 'type' => 'date']],
        'reminders' => [['due_field' => 'start'], ['due_field' => 'end', 'days_before' => 0]],
    ]);
    $record = $this->framework->createRecord($template, ['start' => '2027-01-03', 'end' => '2027-01-04'], project: $this->project);
    $service = app(ReminderService::class);
    $service->schedule($record, 'یادآور شخصی', '2027-01-07 12:00:00');

    $this->framework->applyToRecord($record, $template, ['start' => null]);
    expect($service->getReminder($record)['message'])->toBe('یادآور شخصی');
    $this->owner->currentTeam->members()->detach($this->owner);
    $this->travel(5)->days();
    $this->artisan('kada:framework:reminders')->assertSuccessful();
    $this->assertDatabaseCount('notifications', 0);
});

it('allows an author with create-only rights to set an initial reminder but not modify it afterwards', function () {
    $this->framework->createTemplate([
        'name' => 'ثبت سررسید',
        'fields' => [['key' => 'due', 'type' => 'date']],
        'reminders' => [['due_field' => 'due', 'message' => 'خودکار']],
    ]);
    $member = User::factory()->create();
    $this->project->team->members()->attach($member, ['role' => 'member', 'project_access' => ['default' => ['view', 'create']]]);
    $this->actingAs($member);

    Livewire::test(RecordForm::class, ['project' => $this->project])->set('values.due', '2029-02-01')->call('save')->assertRedirect();
    $record = $this->project->records()->sole();
    $service = app(ReminderService::class);
    expect($service->getReminder($record)['message'])->toBe('خودکار')
        ->and($record->histories()->sole()->snapshot['rows'][0]['key'])->toBe('due')
        ->and(fn () => $service->schedule($record, 'تغییر', '2029-02-02'))->toThrow(AuthorizationException::class);

    Livewire::test(RecordForm::class, ['project' => $this->project])
        ->set('message', 'دستی')->set('dueAt', '2029-02-03T11:00')->call('save')->assertRedirect();
    expect($service->getReminder($this->project->records()->latest('records.id')->first())['message'])->toBe('دستی');
});

it('limits suggestions to the current project and rechecks project privileges before every write', function () {
    $template = $this->framework->createTemplate(['name' => 'مشترک', 'fields' => [['key' => 'name']]]);
    $project = $this->project;
    $other = Project::factory()->for($this->owner->currentTeam)->create();
    $this->framework->createRecord($template, ['name' => 'محرمانه'], project: $other);
    $record = $this->framework->createRecord($template, ['name' => 'عمومی'], project: $project);
    $member = User::factory()->create();
    $project->team->members()->attach($member, ['role' => 'member']);
    $this->actingAs($member);

    $form = Livewire::test(RecordForm::class, compact('project'))->assertSee('عمومی')->assertDontSee('محرمانه')->set('values.name', 'ایجاد');
    $edit = Livewire::test(RecordForm::class, compact('project', 'record'))->set('title', 'ویرایش');
    $project->team->memberships()->where('user_id', $member->id)->sole()->update(['project_access' => ['default' => ['view']]]);
    $form->call('save')->assertForbidden();
    $edit->call('save')->assertForbidden();
    expect($project->records()->count())->toBe(1)->and($record->fresh()->title)->toBe('مشترک');
});
