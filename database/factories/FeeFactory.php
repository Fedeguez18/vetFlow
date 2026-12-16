<?php

namespace Database\Factories;

use App\Models\Fee;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Fee>
 */
class FeeFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->randomElement(['Visita a campo', 'Tacto rectal', 'Vacunación aftosa', 'Castración', 'Raspaje de toros', 'Sangrado brucelosis', 'Cesárea', 'Revisación de toros']).' '.fake()->unique()->numberBetween(1, 9999),
            'price' => fake()->randomElement([5000, 12000, 25000, 40000]),
            'is_active' => true,
        ];
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
