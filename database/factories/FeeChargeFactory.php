<?php

namespace Database\Factories;

use App\Models\Fee;
use App\Models\FeeCharge;
use App\Models\Producer;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FeeCharge>
 */
class FeeChargeFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'producer_id' => Producer::factory(),
            'fee_id' => Fee::factory(),
            'description' => fn (array $attributes) => Fee::find($attributes['fee_id'])?->name ?? 'Visita a campo',
            'price' => fn (array $attributes) => Fee::find($attributes['fee_id'])?->price ?? 10000,
            'catalog_price' => fn (array $attributes) => Fee::find($attributes['fee_id'])?->price,
            'performed_on' => today(),
        ];
    }

    /**
     * A honorario typed by hand, outside the catalog.
     */
    public function withoutCatalog(): static
    {
        return $this->state(['fee_id' => null, 'catalog_price' => null, 'description' => 'Atención de urgencia', 'price' => 15000]);
    }
}
