<?php

use App\Models\OtpChallenge;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Services\OtpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('otp challenges cannot be reused', function () {
    $service = app(OtpService::class);
    [$challenge, $code] = $service->send('۰۹۱۲۱۲۳۴۵۶۷', 'login');

    expect($challenge->phone)->toBe('09121234567')
        ->and($service->verify($challenge, $code, '۰۹۱۲۱۲۳۴۵۶۷', 'login'))->toBeTrue();

    expect(fn () => $service->verify($challenge->fresh(), $code, '09121234567', 'login'))
        ->toThrow(ValidationException::class);
});

test('expired otp codes are rejected', function () {
    $user = User::factory()->create();

    $this->post(route('login.store'), ['phone' => $user->phone])
        ->assertRedirect(route('otp.verify'));

    $code = session('otp_exposed_code');

    OtpChallenge::query()->update(['expires_at' => now()->subMinute()]);

    $this->post(route('otp.verify.submit'), ['code' => $code])
        ->assertSessionHasErrors('code');

    $this->assertGuest();
});

test('otp verification is limited after too many wrong attempts', function () {
    $user = User::factory()->create();

    $this->post(route('login.store'), ['phone' => $user->phone])
        ->assertRedirect(route('otp.verify'));

    $code = session('otp_exposed_code');
    $wrong = $code === '000000' ? '111111' : '000000';

    for ($attempt = 0; $attempt < 5; $attempt++) {
        $this->post(route('otp.verify.submit'), ['code' => $wrong])
            ->assertSessionHasErrors('code');
    }

    $this->post(route('otp.verify.submit'), ['code' => $code])
        ->assertSessionHasErrors('code');

    $this->assertGuest();
    expect(OtpChallenge::query()->sole()->attempts)->toBe(5);
});

test('users can login with persian digits in phone and otp code', function () {
    $user = User::factory()->create(['phone' => '09121234567']);

    $this->post(route('login.store'), ['phone' => '۰۹۱۲۱۲۳۴۵۶۷'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('otp.verify'));

    $code = strtr((string) session('otp_exposed_code'), [
        '0' => '۰',
        '1' => '۱',
        '2' => '۲',
        '3' => '۳',
        '4' => '۴',
        '5' => '۵',
        '6' => '۶',
        '7' => '۷',
        '8' => '۸',
        '9' => '۹',
    ]);

    $this->post(route('otp.verify.submit'), ['code' => $code])
        ->assertSessionHasNoErrors();

    $this->assertAuthenticatedAs($user);
});

test('every user receives a unique uuid used as identifier instead of numeric id', function () {
    $first = User::factory()->create();
    $second = User::factory()->create();

    $serialized = $first->toArray();

    expect($first->uuid)->toBeString()->not->toBeEmpty()
        ->and($first->uuid)->not->toBe($second->uuid)
        ->and($first->getRouteKeyName())->toBe('uuid')
        ->and($serialized)->toHaveKey('uuid')
        ->and($serialized)->not->toHaveKey('id')
        ->and($serialized)->not->toHaveKey('password');
});

test('otp requests are rate limited per phone and ip', function () {
    $user = User::factory()->create();

    for ($attempt = 0; $attempt < 6; $attempt++) {
        $this->post(route('login.store'), ['phone' => $user->phone])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('otp.verify', ['invitation' => null]));
    }

    $this->post(route('login.store'), ['phone' => $user->phone])
        ->assertSessionHasErrors('phone');

    expect(OtpChallenge::query()->count())->toBe(6);
});

test('otp resend requests are rate limited for the same phone and ip', function () {
    $user = User::factory()->create();

    $this->post(route('login.store'), ['phone' => $user->phone])
        ->assertRedirect(route('otp.verify'));

    for ($attempt = 0; $attempt < 5; $attempt++) {
        $this->post(route('otp.resend'))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('otp.verify'));
    }

    $this->post(route('otp.resend'))
        ->assertSessionHasErrors('phone');
});

test('expired invitation query is ignored without exposing the team', function () {
    $owner = User::factory()->create();
    $team = Team::factory()->create(['name' => 'تیم منقضی']);
    $team->members()->attach($owner->id, ['role' => 'owner']);
    $invitation = TeamInvitation::factory()->expired()->create([
        'team_id' => $team->id,
        'phone' => '09121234567',
        'invited_by' => $owner->id,
    ]);

    $this->get(route('login', ['invitation' => $invitation->code]))
        ->assertOk()
        ->assertDontSee('data-test="team-invitation-alert"', false)
        ->assertDontSee('تیم منقضی');

    $this->post(route('login.store', ['invitation' => $invitation->code]), [
        'phone' => '09121234567',
    ])->assertRedirect(route('otp.verify', ['invitation' => $invitation->code]));

    $code = session('otp_exposed_code');

    $this->post(route('otp.verify.submit', ['invitation' => $invitation->code]), [
        'code' => $code,
    ])->assertRedirect(route('welcome.onboarding', [
        'invitation' => $invitation->code,
    ]));

    $user = User::query()->where('phone', '09121234567')->sole();

    $this->get(route('welcome.onboarding', ['invitation' => $invitation->code]))
        ->assertOk()
        ->assertDontSee('data-test="team-invitation-alert"', false)
        ->assertDontSee('تیم منقضی');

    $this->post(route('welcome.onboarding.save', ['invitation' => $invitation->code]), [
        'name' => 'زهرا',
    ])->assertRedirect(route('welcome.onboarding', [
        'invitation' => $invitation->code,
    ]));

    expect($user->fresh()->belongsToTeam($team))->toBeFalse();
});

test('resending invalidates the previous otp code and keeps the invitation context', function () {
    $owner = User::factory()->create();
    $team = Team::factory()->create(['name' => 'تیم دعوت']);
    $team->members()->attach($owner->id, ['role' => 'owner']);
    $invitation = TeamInvitation::factory()->create([
        'team_id' => $team->id,
        'phone' => '09121234567',
        'invited_by' => $owner->id,
    ]);

    $this->post(route('login.store', ['invitation' => $invitation->code]), [
        'phone' => '۰۹۱۲۱۲۳۴۵۶۷',
    ])->assertRedirect(route('otp.verify', ['invitation' => $invitation->code]));

    $previousCode = session('otp_exposed_code');

    $this->post(route('otp.resend', ['invitation' => $invitation->code]))
        ->assertRedirect(route('otp.verify', ['invitation' => $invitation->code]))
        ->assertSessionHas('status');

    $newCode = session('otp_exposed_code');

    expect($newCode)->toBeString()->toMatch('/^\d{6}$/')
        ->and(OtpChallenge::query()->whereNotNull('consumed_at')->count())->toBe(1);

    $this->post(route('otp.verify.submit'), ['code' => $previousCode])
        ->assertSessionHasErrors('code');

    $this->post(route('otp.verify.submit'), ['code' => $newCode])
        ->assertSessionHasNoErrors();

    $user = User::query()->where('phone', '09121234567')->sole();

    $this->assertAuthenticatedAs($user);

    $this->get(route('welcome.onboarding', ['invitation' => $invitation->code]))
        ->assertOk()
        ->assertSee('تیم دعوت');
});

test('the legacy register route keeps the invitation through otp and welcome onboarding', function () {
    $owner = User::factory()->create();
    $team = Team::factory()->create(['name' => 'تیم دعوت قدیمی']);
    $team->members()->attach($owner->id, ['role' => 'owner']);
    $invitation = TeamInvitation::factory()->create([
        'team_id' => $team->id,
        'phone' => '09125556677',
        'invited_by' => $owner->id,
    ]);

    $this->get(route('register', ['invitation' => $invitation->code]))
        ->assertOk()
        ->assertSee('data-test="team-invitation-alert"', false);

    $this->post(route('register.store', ['invitation' => $invitation->code]), [
        'name' => 'علی',
        'phone' => '09125556677',
    ])->assertSessionHasNoErrors()
        ->assertRedirect(route('otp.verify', ['invitation' => $invitation->code]));

    $this->get(route('otp.verify', ['invitation' => $invitation->code]))
        ->assertOk()
        ->assertSee('تیم دعوت قدیمی');

    $code = session('otp_exposed_code');

    $this->post(route('otp.verify.submit', ['invitation' => $invitation->code]), [
        'code' => $code,
    ])->assertSessionHasNoErrors()
        ->assertRedirect(route('khoneh', [
            'current_team' => User::query()->where('phone', '09125556677')->sole()->currentTeam->uuid,
        ]));

    $user = User::query()->where('phone', '09125556677')->sole();

    $this->assertAuthenticatedAs($user);

    Livewire::test('pages::teams.pending-invitations-modal')
        ->assertSee('تیم دعوت قدیمی')
        ->call('acceptInvitation', $invitation->code)
        ->assertHasNoErrors();

    expect($user->fresh()->belongsToTeam($team))->toBeTrue()
        ->and($invitation->fresh()->accepted_at)->not->toBeNull();
});

test('welcome onboarding requires a non-empty name and renames the default personal workspace', function () {
    $this->post(route('login.store'), ['phone' => '09129999999'])
        ->assertRedirect(route('otp.verify'));

    $code = session('otp_exposed_code');

    $this->post(route('otp.verify.submit'), ['code' => $code]);

    $user = User::query()->where('phone', '09129999999')->sole();

    $this->post(route('welcome.onboarding.save'), ['name' => '   '])
        ->assertSessionHasErrors('name');

    expect($user->fresh()->name)->toBe('همسفر تازه');

    $this->post(route('welcome.onboarding.save'), ['name' => 'زهرا'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('welcome.onboarding'));

    expect($user->fresh()->name)->toBe('زهرا')
        ->and($user->fresh()->currentTeam->name)->toBe('میزکار زهرا');
});
