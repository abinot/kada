<?php

use App\Models\User;

test('registration screen can be rendered', function () {
    $response = $this->get(route('register'));

    $response->assertOk()
        ->assertSee('شماره موبایل')
        ->assertDontSee('رمز عبور');
});

test('new users can register with phone OTP and receive a uuid', function () {
    $response = $this->post(route('register.store'), [
        'name' => 'John Doe',
        'phone' => '09121234567',
    ]);

    $response->assertSessionHasNoErrors()
        ->assertRedirect(route('otp.verify'));

    $code = session('otp_exposed_code');

    expect($code)->toBeString()->toMatch('/^\d{6}$/');

    $verified = $this->post(route('otp.verify.submit'), [
        'code' => $code,
    ]);

    $user = User::query()->where('phone', '09121234567')->sole();

    $verified->assertSessionHasNoErrors()
        ->assertRedirect(route('khoneh', ['current_team' => $user->currentTeam->uuid]));

    expect($user->uuid)->toBeString()->not->toBeEmpty()
        ->and($user->phone)->toBe('09121234567')
        ->and($user->currentTeam)->not->toBeNull();

    $this->assertAuthenticatedAs($user);
});

test('new users cannot register with an existing phone number', function () {
    $existing = User::factory()->create();

    $response = $this->post(route('register.store'), [
        'name' => 'Duplicate User',
        'phone' => $existing->phone,
    ]);

    $response->assertSessionHasErrors('phone');

    $this->assertGuest();
});
