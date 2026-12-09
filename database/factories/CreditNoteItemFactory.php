<?php

namespace Database\Factories;

use App\Models\CreditNote;
use App\Models\CreditNoteItem;
use App\Models\SaleItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Returned lines without stock nor balance effects (PaymentService does that).
 *
 * @extends Factory<CreditNoteItem>
 */
class CreditNoteItemFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'credit_note_id' => CreditNote::factory(),
            'sale_item_id' => SaleItem::factory(),
            'quantity' => 1,
            'restocked_quantity' => 1,
            'amount' => fake()->randomElement([500, 1000, 2500]),
        ];
    }
}
