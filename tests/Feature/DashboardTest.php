<?php

use App\Models\User;

test('guests are redirected to the login page', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;

    $response = $this->get(route('khoneh'));
    $response->assertRedirect(route('login'));
});

test('authenticated users can visit the khoneh', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;

    $response = $this
        ->actingAs($user)
        ->get(route('khoneh'));

    $response->assertOk();
});

test('the direct khoneh path renders the workspace dashboard', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;

    $this->actingAs($user)
        ->get('/khoneh')
        ->assertOk()
        ->assertSee('میزکارهای من');

    $this->actingAs($user)
        ->get(route('khoneh', ['current_team' => $team->uuid]))
        ->assertOk()
        ->assertSee('پروژه‌ها');
});
