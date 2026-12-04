<?php

namespace Database\Factories;

use App\Models\RemitoPriceUpdate;
use App\Models\SaleItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Price updates without side effects: they don't change the remito total nor the producer's balance
 * (RemitoRepricingService does that).
 *
 * @extends Factory<RemitoPriceUpdate>
 */
class RemitoPriceUpdateFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'sale_item_id' => SaleItem::factory(),
            'sale_id' => fn (array $attributes) => SaleItem::find($attributes['sale_item_id'])->sale_id,
            'producer_id' => fn (array $attributes) => SaleItem::find($attributes['sale_item_id'])->sale->producer_id,
            'previous_price' => fn (array $attributes) => SaleItem::find($attributes['sale_item_id'])->unit_price,
            'new_price' => fn (array $attributes) => round((float) $attributes['previous_price'] * 1.1, 2),
            'amount' => fn (array $attributes) => round(((float) $attributes['new_price'] - (float) $attributes['previous_price']) * SaleItem::find($attributes['sale_item_id'])->quantity, 2),
        ];
    }
}
