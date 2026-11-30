<?php

namespace Database\Factories;

use App\Models\Person;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Person>
 */
class PersonFactory extends Factory
{
    public function definition(): array
    {
        return [
            'legal_name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'phone' => fake()->e164PhoneNumber(),
            'citizenship' => fake()->randomElement(['PT', 'UA', 'CY', 'GB']),
            'date_of_birth' => fake()->date('Y-m-d', '-25 years'),
            'tax_id' => fake()->numerify('TAX#########'),
            'address' => fake()->address(),
        ];
    }

    public function archived(): static
    {
        return $this->state(fn () => ['archived_at' => now()]);
    }
}
