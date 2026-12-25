<?php

use App\Models\OtpChallenge;
use App\Models\User;
use Illuminate\Support\Facades\Route;

test('password reset routes are not available', function () {
    expect(Route::has('password.request'))->toBeFalse()
        ->and(Route::has('password.reset'))->toBeFalse()
        ->and(Route::has('password.update'))->toBeFalse();

    $this->get('/forgot-password')->assertNotFound();
    $this->get('/reset-password/any-token')->assertNotFound();
});

test('users can resend the OTP code without a password', function () {
    $user = User::factory()->create();

    $this->post(route('login.store'), ['phone' => $user->phone])
        ->assertRedirect(route('otp.verify'));

    $firstChallenge = OtpChallenge::query()->sole();
    $response = $this->post(route('otp.resend'));

    $response->assertSessionHasNoErrors()
        ->assertRedirect(route('otp.verify'));

    expect($firstChallenge->fresh()->consumed_at)->not->toBeNull()
        ->and(OtpChallenge::query()->count())->toBe(2);

    $code = session('otp_exposed_code');

    $this->post(route('otp.verify.submit'), ['code' => $code])
        ->assertSessionHasNoErrors();

    $this->assertAuthenticatedAs($user);
});
