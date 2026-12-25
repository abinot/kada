<?php

use App\Core\Plugins\PluginManager;
use App\Enums\PluginScope;
use App\Jobs\ProcessReminderBatch;
use App\Models\Project;
use App\Models\Record;
use App\Models\User;
use Illuminate\Bus\PendingBatch;
use Illuminate\Support\Facades\Bus;
use Livewire\Livewire;
use Plugins\Reminder\Livewire\ReminderDashboard;
use Plugins\Reminder\Livewire\ReminderPanel;
use Plugins\Reminder\ReminderService;

/** @return array{User, Project, Record, ReminderService} */
function scheduledReminderContext(): array
{
    $owner = User::factory()->create();
    test()->actingAs($owner);
    $project = Project::factory()->for($owner->currentTeam)->create();
    $record = Record::factory()->hasAttached($project)->create(['title' => 'قرارداد']);
    $service = app(ReminderService::class);
    $service->ensureAccessFor($record, $project);

    return [$owner, $project, $record, $service];
}

it('batches only reminders whose local wake-up time has arrived', function () {
    $this->travelTo('2027-01-02 06:29:00');
    [, $project, $record, $service] = scheduledReminderContext();
    $service->schedule($record, 'آینده', '2027-01-02 10:00', ['timezone' => 'Asia/Tehran']);
    $due = Record::factory()->hasAttached($project)->create();
    $service->ensureAccessFor($due);
    $service->schedule($due, 'اکنون', '2027-01-02 09:59', ['timezone' => 'Asia/Tehran']);
    Bus::fake();

    $this->artisan('kada:reminders:process')->assertSuccessful();

    Bus::assertBatched(fn (PendingBatch $batch): bool => $batch->jobs->count() === 1
        && $batch->jobs->first() instanceof ProcessReminderBatch
        && $batch->jobs->first()->recordIds === [$due->id]);
});

it('delivers pre-alerts at the local clock interval, coalesces the final day and ignores stale retries', function () {
    $this->travelTo('2027-01-01 05:00:00');
    [$owner, $project, $record, $service] = scheduledReminderContext();
    $member = User::factory()->create();
    $owner->currentTeam->members()->attach($member, ['role' => 'member']);
    Livewire::test(ReminderPanel::class, compact('project', 'record'))
        ->set('message', 'پیگیری قرارداد')->set('dueAt', '2027-01-05T09:30')
        ->set('reminderTimezone', 'Asia/Tehran')->set('recipientIds', [$member->id])
        ->set('preNotifyEnabled', true)->set('preNotifyStart', '2027-01-01')
        ->set('preNotifyEnd', '2027-01-05')->set('preNotifyInterval', 2)->call('save')->assertHasNoErrors();
    $this->artisan('kada:reminders:process')->assertSuccessful();
    $this->assertDatabaseCount('notifications', 0);

    $this->travel(1)->hour();
    $this->artisan('kada:reminders:process')->assertSuccessful();
    ProcessReminderBatch::dispatchSync([$record->id]);
    expect($member->notifications()->sole()->data['title'])->toContain('پیش‌یادآوری');
    $this->travel(1)->day();
    $this->artisan('kada:reminders:process')->assertSuccessful();
    $this->assertDatabaseCount('notifications', 1);
    $this->travel(1)->day();
    $this->artisan('kada:reminders:process')->assertSuccessful();
    $this->travel(2)->days();
    $this->artisan('kada:reminders:process')->assertSuccessful();
    ProcessReminderBatch::dispatchSync([$record->id]);

    expect($member->notifications()->count())->toBe(3);
    expect($owner->notifications()->count())->toBe(0);
    expect($member->notifications()->first()->data['title'])->toContain('سررسید');
    expect($service->getReminder($record)['notified_at']->format('Y-m-d H:i'))->toBe('2027-01-05 09:30');
    Livewire::test(ReminderPanel::class, compact('project', 'record'))->assertSee('تاریخچهٔ یادآور')->assertSee('اعلان سررسید');
});

it('advances from the original calendar day and local time without replaying missed occurrences', function (string $frequency, string $zone, string $due, string $now, string $next) {
    $this->travelTo($now);
    [$owner, , $record, $service] = scheduledReminderContext();
    $service->schedule($record, 'پیگیری', $due, ['timezone' => $zone, 'recurrence' => $frequency]);

    ProcessReminderBatch::dispatchSync([$record->id]);
    ProcessReminderBatch::dispatchSync([$record->id]);

    $this->assertDatabaseCount('notifications', 1);
    $this->assertDatabaseHas('notifications', ['notifiable_id' => $owner->id, 'record_id' => $record->id]);
    expect($service->getReminder($record)['due_at']->format('Y-m-d H:i P'))->toBe($next);
})->with([
    'daylight saving' => ['daily', 'America/New_York', '2027-03-13 08:45', '2027-03-13 13:45:00', '2027-03-14 08:45 -04:00'],
    'skipped weeks' => ['weekly', 'UTC', '2027-01-01 12:00', '2027-01-24 14:00:00', '2027-01-29 12:00 +00:00'],
    'short month' => ['monthly', 'UTC', '2027-01-31 12:00', '2027-01-31 12:00:00', '2027-02-28 12:00 +00:00'],
]);

it('restores the monthly anchor after February and shifts the pre-alert window with it', function () {
    $this->travelTo('2027-01-31 09:00:00');
    [, , $record, $service] = scheduledReminderContext();
    $service->schedule($record, 'پایان ماه', '2027-01-31 09:00', [
        'recurrence' => 'monthly',
        'pre_notify' => ['enabled' => true, 'start' => '2027-01-29', 'end' => '2027-01-31', 'interval' => 1],
    ]);
    ProcessReminderBatch::dispatchSync([$record->id]);

    $this->travelTo('2027-02-28 09:00:00');
    ProcessReminderBatch::dispatchSync([$record->id]);

    $reminder = $service->getReminder($record);
    expect($reminder['due_at']->toDateString())->toBe('2027-03-31');
    expect($reminder['preview_dates'])->toBe(['2027-03-29', '2027-03-30', '2027-03-31']);
    $this->assertDatabaseCount('notifications', 2);
});

it('snoozes a delivered reminder and keeps completion terminal across record edits and stale jobs', function () {
    $this->travelTo('2027-01-02 09:00:00');
    [, $project, $record, $service] = scheduledReminderContext();
    $service->schedule($record, 'تماس', '2027-01-02 09:00');
    ProcessReminderBatch::dispatchSync([$record->id]);
    $component = Livewire::test(ReminderPanel::class, compact('project', 'record'))
        ->call('snooze', 0)->assertHasErrors('minutes')
        ->call('snooze', 15)->assertSet('dueAt', '2027-01-02T09:15')->assertSee('تعویق 15 دقیقه‌ای');
    $this->travel(14)->minutes();
    ProcessReminderBatch::dispatchSync([$record->id]);
    $this->assertDatabaseCount('notifications', 1);
    $this->travel(1)->minute();
    ProcessReminderBatch::dispatchSync([$record->id]);

    $component->call('complete')->assertSee('انجام شد');
    Livewire::test('pages::projects.records.edit', compact('project', 'record'))
        ->set('title', 'به‌روزشده')->call('save')->assertHasNoErrors();
    ProcessReminderBatch::dispatchSync([$record->id]);

    $this->assertDatabaseCount('notifications', 2);
    expect($service->getReminder($record)['status'])->toBe('done');
    expect($record->pluginValues('reminder')->count())->toBe(4);
    Livewire::test(ReminderDashboard::class)->assertDontSee('تماس');
});

it('rejects forged recipients, invalid zones and unknown recurrence values before saving', function () {
    [, $project, $record] = scheduledReminderContext();
    $outsider = User::factory()->create();

    Livewire::test(ReminderPanel::class, compact('project', 'record'))
        ->set('dueAt', '2027-01-02T10:00')->set('message', 'مهم')
        ->set('recurrence', 'wrong')->set('reminderTimezone', 'nowhere')->call('save')
        ->assertHasErrors(['recurrence', 'reminderTimezone'])
        ->set('recurrence', 'weekly')->set('reminderTimezone', 'UTC')
        ->set('recipientIds', [$outsider->id])->call('save')
        ->assertHasErrors('recipientIds')->assertSee('گیرندگان باید به این پروژه دسترسی داشته باشند.');

    expect($record->pluginValues('reminder')->count())->toBe(0);
});

it('respects project and record permissions even after a form or batch was opened', function () {
    $this->travelTo('2027-01-02 09:00:00');
    [$owner, $project, $record, $service] = scheduledReminderContext();
    $member = User::factory()->create();
    $owner->currentTeam->members()->attach($member, ['role' => 'member']);
    $this->actingAs($member);
    $service->schedule($record, 'به‌روزرسانی', now());
    $panel = Livewire::test(ReminderPanel::class, compact('project', 'record'));
    $project->team->memberships()->where('user_id', $member->id)->sole()->update(['project_access' => ['default' => ['view']]]);

    $panel->call('complete')->assertForbidden();
    ProcessReminderBatch::dispatchSync([$record->id]);

    $this->assertDatabaseCount('notifications', 0);
    expect($service->getReminder($record)['status'])->toBe('pending');
});

it('keeps shared-record broadcasts in the originating project and excludes restricted members', function () {
    $this->travelTo('2027-01-02 09:00:00');
    [$owner, $project, $record, $service] = scheduledReminderContext();
    $other = User::factory()->create();
    $restricted = User::factory()->create();
    $project->team->members()->attach($restricted, ['role' => 'member', 'project_access' => ['default' => []]]);
    $other->currentTeam->members()->attach($owner, ['role' => 'admin']);
    $otherProject = Project::factory()->for($other->currentTeam)->create();
    $record->projects()->attach($otherProject);
    $service->schedule($record, 'محدود به همین پروژه', now(), ['show_all' => true], $project);

    ProcessReminderBatch::dispatchSync([$record->id]);

    $this->assertDatabaseCount('notifications', 1);
    $this->assertDatabaseHas('notifications', ['project_id' => $project->id, 'notifiable_id' => $owner->id]);
    $this->actingAs($other);
    Livewire::test(ReminderDashboard::class)->assertDontSee('محدود به همین پروژه');
    Livewire::test(ReminderPanel::class, ['project' => $otherProject, 'record' => $record])->assertDontSee('محدود به همین پروژه');
});

it('does not silently re-enable a disabled plugin on a page visit or deliver its pending alerts', function () {
    [, $project, $record, $service] = scheduledReminderContext();
    $service->schedule($record, 'غیرفعال', now());
    app(PluginManager::class)->deactivate('reminder', PluginScope::Record, $record->id);

    Livewire::test(ReminderPanel::class, compact('project', 'record'))->assertDontSee('غیرفعال');
    ProcessReminderBatch::dispatchSync([$record->id]);

    $this->assertDatabaseCount('notifications', 0);
});

it('uses workspace defaults for new schedules and respects changes to the workspace grant in open forms and batches', function () {
    $this->travelTo('2027-02-01 08:00:00');
    [$owner, $project, $record, $service] = scheduledReminderContext();
    $plugins = app(PluginManager::class);
    $plugins->activate('reminder', PluginScope::Team, $project->team_id, ['interval_days' => 4], ['records.read', 'reminders.write']);

    Livewire::test('pages::projects.records.create', compact('project'))->assertSet('preNotifyInterval', 4);
    Livewire::test(ReminderPanel::class, compact('project', 'record'))->assertSet('preNotifyInterval', 4);
    $service->schedule($record, 'جلسهٔ تیم', now(), ['pre_notify' => [
        'enabled' => true, 'start' => '2027-01-28', 'end' => '2027-02-01', 'interval' => 2,
    ]]);
    $panel = Livewire::test(ReminderPanel::class, compact('project', 'record'))->assertSet('preNotifyInterval', 2);

    $plugins->activate('reminder', PluginScope::Team, $project->team_id, [], ['records.read']);
    $panel->call('complete')->assertForbidden();
    ProcessReminderBatch::dispatchSync([$record->id]);
    expect($service->visibleRemindersForUser($owner->id, [$project->team_id]))->toHaveCount(1);

    $plugins->deactivate('reminder', PluginScope::Team, $project->team_id);
    Livewire::test('pages::projects.records.create', compact('project'))->assertDontSee('تنظیمات یادآور');
    Livewire::test(ReminderDashboard::class)->assertDontSee('جلسهٔ تیم');
    ProcessReminderBatch::dispatchSync([$record->id]);
    $this->assertDatabaseCount('notifications', 0);

    $plugins->activate('reminder', PluginScope::Team, $project->team_id, [], ['records.read', 'reminders.write']);
    ProcessReminderBatch::dispatchSync([$record->id]);
    $this->assertDatabaseCount('notifications', 1);
});

it('does not rearm the same deadline when the schedule is submitted again after delivery', function () {
    $this->travelTo('2027-01-02 09:00:00');
    [, , $record, $service] = scheduledReminderContext();
    $service->schedule($record, 'تکراری', '2027-01-02 09:00');
    ProcessReminderBatch::dispatchSync([$record->id]);

    $service->schedule($record, 'تکراری', '2027-01-02T09:00');
    ProcessReminderBatch::dispatchSync([$record->id]);

    $this->assertDatabaseCount('notifications', 1);
});

it('skips stale pre-alerts on the deadline day and snoozes a delivered recurrence without shifting its clock', function () {
    $this->travelTo('2027-01-01 09:00:00');
    [, , $record, $service] = scheduledReminderContext();
    $service->schedule($record, 'روزانه', '2027-01-03 10:00', [
        'recurrence' => 'daily',
        'pre_notify' => ['enabled' => true, 'start' => '2027-01-01', 'end' => '2027-01-02', 'interval' => 1],
    ]);
    $this->travel(2)->days();
    ProcessReminderBatch::dispatchSync([$record->id]);
    $this->assertDatabaseCount('notifications', 0);
    $this->travel(1)->hour();
    ProcessReminderBatch::dispatchSync([$record->id]);

    $service->snooze($record, 15);
    $this->travel(15)->minutes();
    ProcessReminderBatch::dispatchSync([$record->id]);

    $this->assertDatabaseCount('notifications', 2);
    expect($service->getReminder($record)['due_at']->toDateTimeString())->toBe('2027-01-04 10:00:00');
});
