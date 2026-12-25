<?php

use App\Models\User;
use Livewire\Livewire;

test('security settings page can be rendered', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)
        ->get(route('security.edit'));

    $response->assertOk();
});

test('security settings page explains passwordless OTP login', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('security.edit'))
        ->assertOk()
        ->assertSee('ورود بدون رمز عبور')
        ->assertDontSee('Update password');

    Livewire::test('pages::settings.security')
        ->assertSee('ورود بدون رمز عبور')
        ->assertDontSee('updatePassword');
});
