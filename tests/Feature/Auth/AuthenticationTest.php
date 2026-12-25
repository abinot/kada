<?php

use App\Models\User;

test('login screen can be rendered', function () {
    $response = $this->get(route('login'));

    $response->assertOk()
        ->assertSee('شماره موبایل')
        ->assertDontSee('رمز عبور');
});

test('users can request an OTP and authenticate with it', function () {
    $user = User::factory()->create();

    $response = $this->post(route('login.store'), [
        'phone' => $user->phone,
    ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('otp.verify'));

    $code = session('otp_exposed_code');

    expect($code)->toBeString()->toMatch('/^\d{6}$/');

    $this->get(route('otp.verify'))
        ->assertOk()
        ->assertSee($code)
        ->assertSee('data-test="otp-exposed-code"', false);

    $verified = $this->post(route('otp.verify.submit'), [
        'code' => $code,
    ]);

    $verified->assertSessionHasNoErrors()
        ->assertRedirect(route('khoneh', ['current_team' => $user->currentTeam->uuid]));

    $this->assertAuthenticatedAs($user);
});

test('the exposed OTP is hidden when exposing is disabled', function () {
    config(['kada.otp.expose_code' => false]);

    $user = User::factory()->create();

    $this->post(route('login.store'), ['phone' => $user->phone])
        ->assertRedirect(route('otp.verify'));

    $code = session('otp_exposed_code');

    expect($code)->toBeString();

    $this->get(route('otp.verify'))
        ->assertOk()
        ->assertDontSee($code)
        ->assertDontSee('data-test="otp-exposed-code"', false);
});

test('unknown phone numbers start unified registration and welcome onboarding', function () {
    $response = $this->post(route('login.store'), [
        'phone' => '09129999999',
    ]);

    $response->assertSessionHasNoErrors()
        ->assertRedirect(route('otp.verify'));

    $this->assertGuest();

    $code = session('otp_exposed_code');

    $verified = $this->post(route('otp.verify.submit'), [
        'code' => $code,
    ]);

    $user = User::query()->where('phone', '09129999999')->sole();

    $verified->assertSessionHasNoErrors()
        ->assertRedirect(route('welcome.onboarding', ['invitation' => null]));

    $this->assertAuthenticatedAs($user);

    $this->get(route('welcome.onboarding'))
        ->assertOk()
        ->assertSee('data-test="welcome-step-name"', false)
        ->assertSee('چه اسمی صدات کنیم؟');

    $this->post(route('welcome.onboarding.save'), ['name' => 'مینا'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('welcome.onboarding'));

    $user->refresh();

    expect($user->name)->toBe('مینا');

    $this->get(route('welcome.onboarding'))
        ->assertOk()
        ->assertSee('data-test="welcome-congrats"', false)
        ->assertSee('href="'.route('khoneh.dashboard').'"', false)
        ->assertSee('مینا جان');
});

test('users can not authenticate with an invalid OTP', function () {
    $user = User::factory()->create();

    $this->post(route('login.store'), ['phone' => $user->phone]);

    $response = $this->post(route('otp.verify.submit'), [
        'code' => '000000',
    ]);

    $response->assertSessionHasErrors('code');

    $this->assertGuest();
});

test('legacy password two factor challenge route is unavailable', function () {
    $this->get('/two-factor-challenge')->assertNotFound();
});

test('users can logout', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->post(route('logout'));

    $response->assertRedirect(route('home'));

    $this->assertGuest();
});
