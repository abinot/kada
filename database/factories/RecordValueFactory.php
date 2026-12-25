<?php

namespace Database\Factories;

use App\Models\Record;
use App\Models\RecordValue;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RecordValue>
 */
class RecordValueFactory extends Factory
{
    public function definition(): array
    {
        return [
            'record_id' => Record::factory(),
            'parent_id' => null,
            'key' => fake()->word(),
            'label' => null,
            'value_type' => 'string',
            'value_string' => fake()->word(),
            'sort_order' => 0,
            'kind' => 'field',
            'plugin_slug' => null,
        ];
    }
}
