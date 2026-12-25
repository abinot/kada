<?php

namespace Database\Seeders;

use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Database\Seeder;

class ApiKeySeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        if (app()->isLocal() && ($user = User::query()->first())) {
            ApiKey::factory()->for($user)->create(['name' => 'نمونه لغوشده', 'revoked_at' => now()]);
        }
    }
}
