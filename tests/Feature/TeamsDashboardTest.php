<?php

use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('lists every workspace as a card that opens in a new tab without changing the current workspace', function () {
    $user = User::factory()->create();
    $first = Team::factory()->create(['name' => 'تیم اول']);
    $second = Team::factory()->create(['name' => 'تیم دوم']);
    $first->members()->attach($user->id, ['role' => 'owner']);
    $second->members()->attach($user->id, ['role' => 'member']);
    $user->update(['current_team_id' => $first->id]);
    $user->refresh();
    $this->actingAs($user);

    $component = Livewire::test('khoneh.teams-list')
        ->assertSee('تیم اول')
        ->assertSee('تیم دوم')
        ->assertSee('ورود')
        ->assertDontSee('تیم فعلی')
        ->assertSeeHtml('target="_blank"')
        ->assertSeeHtml(route('khoneh', ['current_team' => $second->uuid]))
        ->call('openWorkspace', $second->uuid)
        ->assertDispatched('open-workspace', url: route('khoneh', ['current_team' => $second->uuid]));

    expect($user->fresh()->current_team_id)->toBe($first->id);
});

it('prevents switching to a team the user does not belong to', function () {
    $user = User::factory()->create();
    $own = Team::factory()->create();
    $other = Team::factory()->create();
    $own->members()->attach($user->id, ['role' => 'owner']);
    $user->update(['current_team_id' => $own->id]);
    $this->actingAs($user->fresh());

    Livewire::test('khoneh.teams-list')
        ->call('openWorkspace', $other->uuid)
        ->assertForbidden();
});
