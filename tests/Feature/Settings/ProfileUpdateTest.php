<?php

use App\Models\User;
use Livewire\Livewire;

test('profile page is displayed', function () {
    $this->actingAs($user = User::factory()->create());

    $this->get(route('profile.edit'))->assertOk();
});

test('profile information can be updated', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    $response = Livewire::test('pages::settings.profile')
        ->set('name', 'Test User')
        ->set('phone', '۰۹۱۲۵۵۵۵۵۵۵')
        ->call('updateProfileInformation');

    $response->assertHasNoErrors();

    $user->refresh();

    expect($user->name)->toEqual('Test User');
    expect($user->phone)->toEqual('09125555555');
});

test('profile phone must be unique', function () {
    $other = User::factory()->create();
    $user = User::factory()->create();

    $this->actingAs($user);

    Livewire::test('pages::settings.profile')
        ->set('name', 'Unique User')
        ->set('phone', $other->phone)
        ->call('updateProfileInformation')
        ->assertHasErrors(['phone']);

    expect($user->fresh()->phone)->not->toBe($other->phone);
});

test('user can delete their account', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    $response = Livewire::test('pages::settings.delete-user-modal')
        ->set('confirmed', true)
        ->call('deleteUser');

    $response
        ->assertHasNoErrors()
        ->assertRedirect('/');

    expect($user->fresh())->toBeNull();
    expect(auth()->check())->toBeFalse();
});

test('confirmation must be checked to delete account', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    $response = Livewire::test('pages::settings.delete-user-modal')
        ->set('confirmed', false)
        ->call('deleteUser');

    $response->assertHasErrors(['confirmed']);

    expect($user->fresh())->not->toBeNull();
});
