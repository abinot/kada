<?php

use App\Models\Record;
use App\Models\User;
use Livewire\Livewire;

it('finds only permitted active projects and records, including field matches but not plugin metadata', function () {
    $owner = User::factory()->create();
    $user = User::factory()->create();
    $team = $owner->personalTeam();
    $office = $team->projects()->create(['name' => 'گزارش دفتر']);
    $restricted = $team->projects()->create(['name' => 'گزارش مدیریت']);
    $team->members()->attach($user, ['role' => 'member', 'project_access' => ['default' => [], 'projects' => [$office->id => ['view']]]]);
    $visible = Record::create(['title' => 'سند مالی']);
    $visible->projects()->attach([$office->id, $restricted->id]);
    $visible->syncRows([['key' => 'label', 'value' => 'گزارش اصلی', 'type' => 'string']]);
    $hidden = Record::create(['title' => 'گزارش حقوق']);
    $hidden->projects()->attach($restricted);
    $hidden->projects()->attach($office, ['is_active' => false]);
    $visible->pluginValues('reminder')->create(['key' => 'message', 'value_type' => 'string', 'value_string' => 'پیام مخفی', 'plugin_slug' => 'reminder']);

    $this->actingAs($user);
    $palette = Livewire::test('command-palette')->assertSee('کلیدهای API')
        ->set('search', 'گزارش')
        ->assertSee($office->name)->assertDontSee($restricted->name)
        ->assertSee($visible->title)->assertDontSee($hidden->title)
        ->assertSee(route('projects.records.show', [$team, $office, $visible]))
        ->set('search', 'مخفی')->assertDontSee($visible->title);

    $team->members()->detach($user);
    $palette->set('search', 'گزارش')->assertDontSee($office->name)->assertDontSee($visible->title);
});
