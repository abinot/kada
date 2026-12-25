<?php

namespace Database\Factories;

use App\Models\Project;
use App\Models\Record;
use App\Models\RecordComment;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RecordComment>
 */
class RecordCommentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'user_name' => fn (array $attributes): string => User::query()->whereKey($attributes['user_id'])->sole()->name,
            'project_id' => fn (array $attributes): int => Project::factory()->create([
                'team_id' => User::query()->whereKey($attributes['user_id'])->sole()->current_team_id,
            ])->id,
            'record_id' => fn (array $attributes): int => Record::factory()
                ->hasAttached(Project::query()->whereKey($attributes['project_id'])->sole())
                ->create(['created_by' => $attributes['user_id']])->id,
            'body' => fake()->sentence(),
            'mentions' => [],
        ];
    }
}
