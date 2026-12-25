<?php

namespace Database\Factories;

use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ApiKey>
 */
class ApiKeyFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $token = 'kada_'.bin2hex(random_bytes(32));

        return [
            'user_id' => User::factory(),
            'name' => fake()->word(),
            'prefix' => substr($token, 0, 13),
            'token_hash' => hash('sha256', $token),
            'scope' => ['all' => true, 'teams' => [], 'projects' => []],
            'read_only' => true,
        ];
    }
}
