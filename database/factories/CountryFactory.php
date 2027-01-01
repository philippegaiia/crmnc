<?php

namespace Database\Factories;

use App\Models\Country;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Country>
 */
class CountryFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            // Never a real code, so it cannot clash with a country a test creates itself.
            'code' => fake()->unique()->regexify('[A-Z][0-9]'),
            'name_fr' => fake()->country(),
            'name_en' => fake()->country(),
        ];
    }
}
