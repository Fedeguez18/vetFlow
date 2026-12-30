<?php

namespace App\Models;

use Database\Factories\FeeChargeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A honorario loaded to a producer's account, waiting to be sent in a remito. Its description, price and
 * date can still be changed; once remitted it becomes a sale item and the charge is deleted. One from the
 * catalog keeps the catalog price it was based on, so it follows later catalog price changes.
 */
#[Fillable(['producer_id', 'fee_id', 'description', 'quantity', 'price', 'catalog_price', 'performed_on', 'user_id'])]
class FeeCharge extends Model
{
    /** @use HasFactory<FeeChargeFactory> */
    use HasFactory;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'quantity' => 1,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'price' => 'decimal:2',
            'catalog_price' => 'decimal:2',
            'performed_on' => 'date',
        ];
    }

    /**
     * Amount of the line: the quantity at the price of each one.
     */
    public function subtotal(): float
    {
        return round($this->quantity * (float) $this->price, 2);
    }

    /**
     * @return BelongsTo<Producer, $this>
     */
    public function producer(): BelongsTo
    {
        return $this->belongsTo(Producer::class);
    }

    /**
     * @return BelongsTo<Fee, $this>
     */
    public function fee(): BelongsTo
    {
        return $this->belongsTo(Fee::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
