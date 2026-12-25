<?php

use App\Jobs\DeliverNotification;
use App\Mail\CenterNotification;
use App\Models\Project;
use App\Models\Record;
use App\Models\User;
use App\Services\NotificationCenter;
use App\Services\NotificationPreferences;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

it('requires a signed-in user to view the inbox', function () {
    $this->get(route('notifications.index'))->assertRedirectToRoute('login');
});

it('lists escaped notices, counts only unread items and marks the current recipient’s notices read', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $project = Project::factory()->for($user->currentTeam)->create();
    $record = Record::factory()->hasAttached($project)->create();
    $center = app(NotificationCenter::class);
    $center->send($other, 'شخصی دیگر', 'پنهان');
    $center->send($user, 'عمومی', 'اول');
    $id = $user->notifications()->sole()->id;
    $center->send($user, '<script>title</script>', '<b>پیام</b>', $project, $record);

    $this->actingAs($user)->get(route('notifications.index'))
        ->assertSee('مرکز اعلان‌ها')->assertSee('2 خوانده‌نشده')
        ->assertSee('&lt;script&gt;title&lt;/script&gt;', false)->assertDontSee('<script>title</script>', false)
        ->assertSee('&lt;b&gt;پیام&lt;/b&gt;', false)->assertDontSee('<b>پیام</b>', false)
        ->assertSee(route('projects.records.show', ['current_team' => $project->team, 'project' => $project, 'record' => $record], false))
        ->assertDontSee('شخصی دیگر');

    Livewire::test('pages::notifications.index')->call('markRead', $id)
        ->set('unreadOnly', true)->assertDontSee('عمومی')
        ->call('markAllRead')->assertSee('همهٔ اعلان‌ها را خوانده‌اید.');
    Livewire::test('notification-center')->assertDontSee('data-test="unread-count"', false);
    expect($user->unreadNotifications()->count())->toBe(0);
    expect($other->unreadNotifications()->count())->toBe(1);
});

it('does not leak a notice by id across users or after membership is revoked', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $owner->currentTeam->members()->attach($member, ['role' => 'member']);
    $project = Project::factory()->for($owner->currentTeam)->create();
    $center = app(NotificationCenter::class);
    $center->send($member, 'خصوصی', 'پیام مهم', $project);
    $id = $member->notifications()->sole()->id;
    $this->actingAs($owner);

    Livewire::test('pages::notifications.index')->call('markRead', $id)->assertNotFound();
    $owner->currentTeam->members()->detach($member);
    $this->actingAs($member);
    Livewire::test('pages::notifications.index')->assertDontSee('خصوصی')->call('markAllRead')->call('markRead', $id)->assertNotFound();
    expect($center->unreadCount($member))->toBe(0);
    $this->assertDatabaseHas('notifications', ['id' => $id, 'read_at' => null]);
});

it('rechecks the sender, recipient and active record link before sending or showing a project notice', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $owner->currentTeam->members()->attach($member, ['role' => 'member', 'project_access' => ['default' => []]]);
    $project = Project::factory()->for($owner->currentTeam)->create();
    $record = Record::factory()->hasAttached($project)->create();
    $center = app(NotificationCenter::class);

    $center->send($member, 'محدود', '', $project, $record);
    $this->actingAs($member);
    $center->send($owner, 'فرستنده غیرمجاز', '', $project, $record);
    $this->actingAs($owner);
    $center->send($owner, 'بدون پروژه', '', null, $record);
    $center->send($owner, 'مجاز', '', $project, $record);
    $record->projects()->updateExistingPivot($project, ['is_active' => false]);
    $center->send($owner, 'غیرفعال', '', $project, $record);

    $this->assertDatabaseCount('notifications', 1);
    expect($center->unreadCount($owner))->toBe(0);
    $this->get(route('notifications.index'))->assertDontSee('مجاز');
});

it('delivers only opted-in channels through the configured providers and suppresses replayed jobs', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    config([
        'notification_center.email.enabled' => true, 'mail.default' => 'smtp',
        'notification_center.sms' => ['url' => 'https://messaging.test/sms', 'token' => 'sms-token'],
        'notification_center.push' => ['url' => 'https://messaging.test/push', 'token' => 'push-token', 'public_key' => 'public-key'],
    ]);
    Mail::fake();
    Http::preventStrayRequests();
    Http::fake(['https://messaging.test/sms' => Http::response([], 202), 'https://messaging.test/push' => Http::response([], 201)]);
    $subscription = ['endpoint' => 'https://push.test/device', 'keys' => ['p256dh' => 'key', 'auth' => 'auth']];
    Livewire::test('pages::notifications.index')
        ->assertSee('public-key')->assertDontSee('push-token')->assertDontSee('sms-token')
        ->set('timezone', 'Asia/Tehran')->set('sms', true)->set('email', 'recipient@example.test')
        ->call('savePreferences')->call('subscribe', $subscription)->assertHasNoErrors();
    $center = app(NotificationCenter::class);

    $center->send($user->fresh(), 'سررسید', 'پیگیری');
    $notice = $user->notifications()->sole();
    foreach (['email', 'sms', 'push'] as $channel) {
        DeliverNotification::dispatchSync($notice->id, $channel);
    }

    expect($user->fresh()->notification_preferences)->not->toContain('recipient@example.test', 'push.test/device');
    expect($notice->data['channels'])->toMatchArray(['email' => 'sent', 'sms' => 'sent', 'push' => 'sent']);
    Mail::assertSent(CenterNotification::class, 'recipient@example.test');
    Mail::assertSentCount(1);
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://messaging.test/sms'
        && $request->hasHeader('Authorization', 'Bearer sms-token') && $request->hasHeader('Idempotency-Key', $notice->id.':sms')
        && $request['to'] === $user->phone && $request['message'] === "سررسید\nپیگیری");
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://messaging.test/push'
        && $request['subscription'] === $subscription && $request['payload']['body'] === 'پیگیری');
    Livewire::test('pages::notifications.index')->call('unsubscribe');
    expect(app(NotificationPreferences::class)->for($user->fresh())['push'])->toBeNull();
});

it('validates channel preferences and never renders unescaped mail content', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test('pages::notifications.index')->set('timezone', 'Invalid')->set('email', 'broken')
        ->call('savePreferences')->assertHasErrors(['timezone', 'email'])->assertSee('نشانی ایمیل معتبر وارد کنید.');

    expect($user->fresh()->notification_preferences)->toBeNull();
    expect((new CenterNotification('<script>عنوان</script>', '<b>پیام</b>'))->render())
        ->toContain('&lt;script&gt;عنوان&lt;/script&gt;', '&lt;b&gt;پیام&lt;/b&gt;')
        ->not->toContain('<script>عنوان</script>', '<b>پیام</b>');
});

it('checks project access again at delivery even when access was valid at enqueue time', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $owner->currentTeam->members()->attach($member, ['role' => 'member']);
    $project = Project::factory()->for($owner->currentTeam)->create();
    config(['notification_center.sms' => ['url' => 'https://messaging.test/sms', 'token' => 'test']]);
    app(NotificationPreferences::class)->update($member, ['sms' => true]);
    Queue::fake([DeliverNotification::class]);
    Http::preventStrayRequests();
    Http::fake(['https://messaging.test/sms' => Http::response([], 202)]);
    app(NotificationCenter::class)->send($member, 'خصوصی', 'پیام', $project);
    $owner->currentTeam->members()->detach($member);

    $id = $member->notifications()->sole()->id;
    Queue::assertPushed(DeliverNotification::class, fn (DeliverNotification $job): bool => $job->notificationId === $id && $job->channel === 'sms');
    app()->call([new DeliverNotification($id, 'sms'), 'handle']);

    Http::assertNothingSent();
    expect($member->notifications()->sole()->data['channels']['sms'])->toBe('skipped');
});

it('retries a transient gateway error with the same idempotency key but stops on permanent rejection', function () {
    $user = User::factory()->create();
    config(['notification_center.sms' => ['url' => 'https://messaging.test/sms', 'token' => 'test']]);
    app(NotificationPreferences::class)->update($user, ['sms' => true]);
    Queue::fake([DeliverNotification::class]);
    Http::preventStrayRequests();
    Http::fake(['https://messaging.test/sms' => Http::sequence()->pushStatus(503)->pushStatus(400)]);
    app(NotificationCenter::class)->send($user, 'پیگیری', 'در انتظار');
    $notice = $user->notifications()->sole();
    $job = (new DeliverNotification($notice->id, 'sms'))->withFakeQueueInteractions();

    expect(fn () => app()->call([$job, 'handle']))->toThrow(RuntimeException::class);
    expect($notice->refresh()->data['channels']['sms'])->toBe('queued');
    app()->call([$job, 'handle']);
    app()->call([$job, 'handle']);

    Queue::assertPushedOnce(DeliverNotification::class);
    $job->assertFailed();
    Http::assertSentCount(2);
    Http::assertNotSent(fn (Request $request): bool => ! $request->hasHeader('Idempotency-Key', $notice->id.':sms'));
    expect($notice->refresh()->data['channels']['sms'])->toBe('failed');
});

it('keeps the number of database reads constant as more projects and recipients join a batch', function () {
    $owner = User::factory()->create();
    $members = User::factory()->count(4)->create();
    $owner->currentTeam->members()->attach($members, ['role' => 'member']);
    $projects = Project::factory()->count(4)->for($owner->currentTeam)->create();
    $center = app(NotificationCenter::class);
    $messages = [];
    foreach ($projects as $project) {
        foreach ([$owner, ...$members] as $user) {
            $messages[] = ['project' => $project, 'user' => $user, 'title' => 'گروهی', 'body' => 'پیام', 'record' => null];
        }
    }
    $queries = 0;
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        if (str_starts_with($query->sql, 'select')) {
            $queries++;
        }
    });

    $center->sendMany([$messages[0]]);
    $center->unreadCount($owner);
    $baseline = $queries;
    $queries = 0;
    $center->sendMany(array_slice($messages, 1));
    $count = $center->unreadCount($owner);

    expect($queries)->toBe($baseline);
    expect($count)->toBe(4);
    $this->assertDatabaseCount('notifications', 20);
});
