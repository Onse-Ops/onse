<?php

namespace Database\Factories;

use App\Enums\EntityStatus;
use App\Models\Entity;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Entity>
 */
class EntityFactory extends Factory
{
    public function definition(): array
    {
        $name = fake()->unique()->company();

        return [
            'code' => strtoupper(fake()->unique()->lexify('???')).fake()->numberBetween(10, 99),
            'name' => $name,
            'legal_name' => $name.' Ltd',
            'country' => fake()->randomElement(['PT', 'UA', 'EE', 'CY', 'GB', 'US']),
            'functional_currency' => fake()->randomElement(['EUR', 'USD', 'UAH']),
            'status' => EntityStatus::Active,
        ];
    }
}
