<?php

use App\Core\Plugins\PluginManager;
use App\Enums\PluginScope;
use App\Models\Project;
use App\Models\Record;
use App\Models\RecordValue;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Plugins\Reminder\Livewire\ReminderDashboard;
use Plugins\Reminder\Livewire\ReminderPanel;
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
        'name' => 'پروژه یادآور',
    ]);

    $this->record = Record::create(['title' => 'رکورد یادآور']);
    $this->record->projects()->attach($this->project->id);
    $this->record->syncValues(['name' => 'داده اصلی']);

    $this->actingAs($this->user);
});

it('renders the reminder page, activates record reminder access and links from record show', function () {
    $this->get(route('reminder.record', [
        'current_team' => $this->team,
        'project' => $this->project,
        'record' => $this->record,
    ]))
        ->assertOk()
        ->assertSee('یادآور رکورد')
        ->assertSee('ذخیره یادآور');

    $manager = app(PluginManager::class);

    expect($manager->isEnabledFor('reminder', PluginScope::Record, $this->record->id))->toBeTrue()
        ->and($manager->allows('reminder', 'records.read', PluginScope::Record, $this->record->id))->toBeTrue()
        ->and($manager->allows('reminder', 'reminders.write', PluginScope::Record, $this->record->id))->toBeTrue();

    $this->get(route('projects.records.show', [
        'current_team' => $this->team,
        'project' => $this->project,
        'record' => $this->record,
    ]))
        ->assertOk()
        ->assertSee('یادآور');
});

it('schedules, completes and clears a reminder on shared record_values without touching core data', function () {
    $component = Livewire::test(ReminderPanel::class, [
        'project' => $this->project,
        'record' => $this->record,
    ])
        ->set('message', 'تماس با مشتری')
        ->set('dueAt', '2026-12-25T09:30')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('formError', '')
        ->assertSee('در انتظار');

    expect(RecordValue::query()
        ->where('record_id', $this->record->id)
        ->where('plugin_slug', 'reminder')
        ->count())->toBe(4)
        ->and($this->record->fresh()->getValue('name'))->toBe('داده اصلی')
        ->and($this->record->fresh()->data)->toBe(['name' => 'داده اصلی'])
        ->and(app(ReminderService::class)->getReminder($this->record)['message'])->toBe('تماس با مشتری')
        ->and(app(ReminderService::class)->getReminder($this->record)['due_at']->format('Y-m-d H:i'))->toBe('2026-12-25 09:30')
        ->and(app(ReminderService::class)->getReminder($this->record)['status'])->toBe('pending');

    $component->call('complete')
        ->assertHasNoErrors()
        ->assertSee('انجام‌شده');

    expect(app(ReminderService::class)->getReminder($this->record)['status'])->toBe('done');

    $component->call('clear')
        ->assertSet('message', '')
        ->assertSet('dueAt', '')
        ->assertSet('reminder', []);

    expect(RecordValue::query()
        ->where('record_id', $this->record->id)
        ->where('plugin_slug', 'reminder')
        ->count())->toBe(0)
        ->and($this->record->fresh()->getValue('name'))->toBe('داده اصلی');
});

it('persists recipient visibility, show-all and pre-notification options additively', function () {
    $member = User::factory()->create();
    $this->team->members()->attach($member->id, ['role' => 'member']);
    $member->update(['current_team_id' => $this->team->id]);

    Livewire::test(ReminderPanel::class, [
        'project' => $this->project,
        'record' => $this->record,
    ])
        ->set('message', 'پیگیری قرارداد')
        ->set('dueAt', '2026-12-31T10:00')
        ->set('recipientIds', [$member->id])
        ->assertSet('showMe', false)
        ->assertSet('showAll', false)
        ->set('preNotifyEnabled', true)
        ->set('preNotifyStart', '2026-12-01')
        ->set('preNotifyEnd', '2026-12-31')
        ->set('preNotifyInterval', 1)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('formError', '');

    $service = app(ReminderService::class);
    $reminder = $service->getReminder($this->record);

    expect($reminder['show_me'])->toBeFalse()
        ->and($reminder['show_all'])->toBeFalse()
        ->and($reminder['recipient_ids'])->toBe([$member->id])
        ->and($reminder['pre_notify'])->toMatchArray([
            'enabled' => true,
            'start' => '2026-12-01',
            'end' => '2026-12-31',
            'interval' => 1,
        ])
        ->and($reminder['preview_dates'])->toHaveCount(31)
        ->and($reminder['preview_dates'][0])->toBe('2026-12-01')
        ->and($reminder['preview_dates'][30])->toBe('2026-12-31');

    expect(RecordValue::query()
        ->where('record_id', $this->record->id)
        ->where('plugin_slug', 'reminder')
        ->pluck('key')
        ->all())->toContain(
            'message',
            'due_at',
            'status',
            'notified_at',
            'show_me',
            'show_all',
            'recipient_ids',
            'pre_notify',
        );

    expect($service->visibleRemindersForUser($this->user->id, [$this->team->id]))
        ->toHaveCount(0)
        ->and($service->visibleRemindersForUser($member->id, [$this->team->id]))
        ->toHaveCount(1)
        ->and($service->visibleRemindersForUser($member->id, [$this->team->id])->first()->is($this->record))
        ->toBeTrue();
});

it('forces show-me and exposes show-all reminders to every workspace member', function () {
    $member = User::factory()->create();
    $this->team->members()->attach($member->id, ['role' => 'member']);
    $member->update(['current_team_id' => $this->team->id]);

    Livewire::test(ReminderPanel::class, [
        'project' => $this->project,
        'record' => $this->record,
    ])
        ->set('message', 'همه اعضا ببینند')
        ->set('dueAt', '2026-12-30T09:00')
        ->set('showAll', true)
        ->assertSet('showMe', true)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('formError', '');

    $service = app(ReminderService::class);
    $reminder = $service->getReminder($this->record);

    expect($reminder['show_all'])->toBeTrue()
        ->and($reminder['show_me'])->toBeTrue()
        ->and($service->visibleRemindersForUser($member->id, [$this->team->id]))
        ->toHaveCount(1)
        ->and($service->visibleRemindersForUser($this->user->id, [$this->team->id]))
        ->toHaveCount(1);
});

it('shows show-me reminders to the owner before due and hides them from other members on the dashboard', function () {
    $this->record->update(['created_by' => $this->user->id]);

    $member = User::factory()->create();
    $this->team->members()->attach($member->id, ['role' => 'member']);
    $member->update(['current_team_id' => $this->team->id]);

    $service = app(ReminderService::class);
    $service->ensureAccessFor($this->record);
    $service->schedule($this->record, 'یادآور خصوصی مالک', '2030-01-01 10:00', [
        'show_me' => true,
        'show_all' => false,
        'recipient_ids' => [],
        'pre_notify' => ['enabled' => false],
    ]);

    expect($service->visibleRemindersForUser($this->user->id, [$this->team->id]))->toHaveCount(1)
        ->and($service->visibleRemindersForUser($member->id, [$this->team->id]))->toHaveCount(0);

    $this->actingAs($member);

    Livewire::test(ReminderDashboard::class)
        ->assertDontSee('یادآور خصوصی مالک');

    $this->actingAs($this->user);

    Livewire::test(ReminderDashboard::class)
        ->assertSee('یادآور خصوصی مالک');
});

it('forces exclusive show-all and recipient options and validates pre-notification ranges', function () {
    $member = User::factory()->create();
    $this->team->members()->attach($member->id, ['role' => 'member']);
    $member->update(['current_team_id' => $this->team->id]);

    $component = Livewire::test(ReminderPanel::class, [
        'project' => $this->project,
        'record' => $this->record,
    ])
        ->set('showAll', true)
        ->assertSet('showMe', true)
        ->set('showMe', false)
        ->assertSet('showMe', true)
        ->set('recipientIds', [$member->id])
        ->assertSet('showMe', false)
        ->assertSet('showAll', false)
        ->set('preNotifyEnabled', true)
        ->set('preNotifyStart', '2026-12-31')
        ->set('preNotifyEnd', '2026-12-01')
        ->set('preNotifyInterval', 1)
        ->set('message', 'یادآور دارای بازه نامعتبر')
        ->set('dueAt', '2027-01-01T10:00')
        ->call('save')
        ->assertHasErrors(['preNotifyEnd']);

    expect(RecordValue::query()
        ->where('record_id', $this->record->id)
        ->where('plugin_slug', 'reminder')
        ->count())->toBe(0);

    $component
        ->set('preNotifyStart', '2026-12-01')
        ->set('preNotifyEnd', '2026-12-31')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('formError', '');

    $reminder = app(ReminderService::class)->getReminder($this->record);

    expect($reminder['show_me'])->toBeFalse()
        ->and($reminder['show_all'])->toBeFalse()
        ->and($reminder['recipient_ids'])->toBe([$member->id]);
});

it('shows a reminder with no dashboard audience only to its owner once due', function () {
    $this->record->update(['created_by' => $this->user->id]);

    $member = User::factory()->create();
    $this->team->members()->attach($member->id, ['role' => 'member']);
    $member->update(['current_team_id' => $this->team->id]);

    $service = app(ReminderService::class);
    $service->ensureAccessFor($this->record);
    $options = [
        'show_me' => false,
        'show_all' => false,
        'recipient_ids' => [],
        'pre_notify' => ['enabled' => false],
    ];

    $service->schedule($this->record, 'یادآور سررسید', '2030-01-01 10:00', $options);

    expect($service->getReminder($this->record)['show_me'])->toBeFalse()
        ->and($service->visibleRemindersForUser($this->user->id, [$this->team->id]))->toHaveCount(0)
        ->and($service->visibleRemindersForUser($member->id, [$this->team->id]))->toHaveCount(0);

    $service->schedule($this->record, 'یادآور سررسید', '2020-01-01 10:00', $options);

    expect($service->visibleRemindersForUser($this->user->id, [$this->team->id]))->toHaveCount(1)
        ->and($service->visibleRemindersForUser($member->id, [$this->team->id]))->toHaveCount(0);
});

it('previews long pre-notification ranges in chunks of fifteen with load more', function () {
    $component = Livewire::test(ReminderPanel::class, [
        'project' => $this->project,
        'record' => $this->record,
    ])
        ->set('preNotifyEnabled', true)
        ->set('preNotifyStart', '2026-12-01')
        ->set('preNotifyEnd', '2026-12-31')
        ->set('preNotifyInterval', 1)
        ->assertSee('data-test="reminder-preview-dates"', false)
        ->assertSee('data-test="reminder-load-more-box"', false)
        ->assertSee('بارگذاری ادامه ۱۵ تاریخ دیگر');

    expect($component->get('previewLimit'))->toBe(15)
        ->and($component->instance()->reminderPreviewTotal())->toBe(31)
        ->and($component->instance()->reminderPreviewDates())->toHaveCount(15)
        ->and($component->instance()->reminderHasMorePreview())->toBeTrue()
        ->and($component->instance()->reminderRemainingPreview())->toBe(16);

    $component->call('loadMorePreview', 15);

    expect($component->instance()->reminderPreviewDates())->toHaveCount(30)
        ->and($component->instance()->reminderRemainingPreview())->toBe(1)
        ->and($component->instance()->reminderHasMorePreview())->toBeTrue();

    $component->call('loadMorePreview', 15)
        ->assertDontSee('data-test="reminder-load-more-box"', false);

    expect($component->instance()->reminderPreviewDates())->toHaveCount(31)
        ->and($component->instance()->reminderRemainingPreview())->toBe(0)
        ->and($component->instance()->reminderHasMorePreview())->toBeFalse();
});

it('resets the preview chunk size after changing dates and respects custom pre-notification intervals', function () {
    $component = Livewire::test(ReminderPanel::class, [
        'project' => $this->project,
        'record' => $this->record,
    ])
        ->set('preNotifyEnabled', true)
        ->set('preNotifyStart', '2026-12-01')
        ->set('preNotifyEnd', '2026-12-31')
        ->set('preNotifyInterval', 1)
        ->call('loadMorePreview', 15)
        ->assertSet('previewLimit', 30)
        ->set('preNotifyStart', '2026-11-01')
        ->assertSet('previewLimit', 15)
        ->set('preNotifyStart', '2026-12-01')
        ->set('preNotifyInterval', 5)
        ->assertSet('previewLimit', 15);

    expect($component->instance()->reminderPreviewTotal())->toBe(7)
        ->and($component->instance()->reminderPreviewDates())->toBe([
            '2026-12-01',
            '2026-12-06',
            '2026-12-11',
            '2026-12-16',
            '2026-12-21',
            '2026-12-26',
            '2026-12-31',
        ])
        ->and($component->instance()->reminderHasMorePreview())->toBeFalse();
});

it('renders visible pending reminders on the dashboard for involved users', function () {
    $member = User::factory()->create();
    $this->team->members()->attach($member->id, ['role' => 'member']);
    $member->update(['current_team_id' => $this->team->id]);

    Livewire::test(ReminderPanel::class, [
        'project' => $this->project,
        'record' => $this->record,
    ])
        ->set('message', 'یادآور داشبورد')
        ->set('dueAt', '2026-12-28T08:00')
        ->set('showAll', true)
        ->call('save')
        ->assertHasNoErrors();

    $this->actingAs($member);

    Livewire::test(ReminderDashboard::class)
        ->assertSee('data-test="reminder-dashboard"', false)
        ->assertSee('یادآور داشبورد');
});

it('validates reminder input before storing anything', function () {
    Livewire::test(ReminderPanel::class, [
        'project' => $this->project,
        'record' => $this->record,
    ])
        ->set('message', '')
        ->set('dueAt', '')
        ->call('save')
        ->assertHasErrors(['message', 'dueAt']);

    Livewire::test(ReminderPanel::class, [
        'project' => $this->project,
        'record' => $this->record,
    ])
        ->set('message', 'یادآور')
        ->set('dueAt', 'not-a-date')
        ->call('save')
        ->assertHasErrors(['dueAt']);

    expect(RecordValue::query()
        ->where('record_id', $this->record->id)
        ->where('plugin_slug', 'reminder')
        ->count())->toBe(0);
});

it('blocks access to reminder pages for other teams and unattached records', function () {
    $otherTeam = Team::factory()->create();
    $otherUser = User::factory()->create();
    $otherTeam->members()->attach($otherUser->id, ['role' => 'owner']);
    $otherUser->update(['current_team_id' => $otherTeam->id]);
    $otherUser->refresh();

    $this->actingAs($otherUser);

    $this->get(route('reminder.record', [
        'current_team' => $otherTeam,
        'project' => $this->project,
        'record' => $this->record,
    ]))->assertNotFound();

    $looseRecord = Record::create(['title' => 'رکورد بدون اتصال']);

    $this->actingAs($this->user);

    $this->get(route('reminder.record', [
        'current_team' => $this->team,
        'project' => $this->project,
        'record' => $looseRecord,
    ]))->assertNotFound();
});
