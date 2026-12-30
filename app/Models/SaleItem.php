<?php

namespace App\Models;

use App\Support\Pricing;
use App\Support\Quantity;
use Database\Factories\SaleItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['sale_id', 'product_id', 'description', 'fee_id', 'catalog_price', 'performed_on', 'quantity', 'returned_quantity', 'sold_by_weight', 'unit_price', 'subtotal'])]
class SaleItem extends Model
{
    /** @use HasFactory<SaleItemFactory> */
    use HasFactory;

    /**
     * Name of the lines that charge the veterinarian's work instead of a product.
     */
    public const FEE_NAME = 'Honorarios';

    /**
     * A honorarios line: no product, no stock, the work described at the mostrador.
     */
    public function isFee(): bool
    {
        return $this->product_id === null;
    }

    /**
     * What the line printed on tickets, remitos and the audit: the work described ("Vacunación…") or the product name.
     */
    public function name(): string
    {
        if ($this->isFee()) {
            return $this->description ?: self::FEE_NAME;
        }

        return $this->product?->name ?? 'Producto eliminado';
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'returned_quantity' => 'integer',
            'sold_by_weight' => 'boolean',
            'unit_price' => 'decimal:2',
            'subtotal' => 'decimal:2',
            'catalog_price' => 'decimal:2',
            'performed_on' => 'date',
        ];
    }

    /**
     * "3" units or "2,5 kg" / "350 g": the line's quantity, or the given one in the line's unit.
     */
    public function formattedQuantity(?int $quantity = null): string
    {
        return Quantity::format($quantity ?? $this->quantity, $this->sold_by_weight);
    }

    /**
     * What the producer still has of the line: the quantity minus what was given back in credit notes.
     */
    public function remainingQuantity(): int
    {
        return max(0, $this->quantity - (int) $this->returned_quantity);
    }

    /**
     * Value at the given unit price of the part of the line the producer kept (returned goods are no longer owed).
     */
    public function keptValueAt(float $price): float
    {
        return $this->quantity > 0 ? $this->valueAt($price) * $this->remainingQuantity() / $this->quantity : 0.0;
    }

    /**
     * "$8.000/kg" for weight items, the plain unit price otherwise.
     */
    public function formattedUnitPrice(): string
    {
        return Pricing::money($this->unit_price).($this->sold_by_weight ? '/kg' : '');
    }

    /**
     * Get the sale that owns the item.
     *
     * @return BelongsTo<Sale, $this>
     */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    /**
     * Price updates of this line while its remito was unpaid.
     *
     * @return HasMany<RemitoPriceUpdate, $this>
     */
    public function priceUpdates(): HasMany
    {
        return $this->hasMany(RemitoPriceUpdate::class);
    }

    /**
     * The price the line is valued at today: the last price update, or the sale price.
     */
    public function currentPrice(): float
    {
        $last = $this->priceUpdates->sortBy('id')->last();

        return (float) ($last?->new_price ?? $this->unit_price);
    }

    /**
     * Value of the whole line at the given unit price, keeping the proportion of the sale (an amount
     * typed for a weight line follows the price per kg the same way).
     */
    public function valueAt(float $price): float
    {
        return (float) $this->unit_price > 0
            ? (float) $this->subtotal * $price / (float) $this->unit_price
            : (float) $this->subtotal;
    }

    /**
     * Credit note lines that gave back part of this line.
     *
     * @return HasMany<CreditNoteItem, $this>
     */
    public function creditNoteItems(): HasMany
    {
        return $this->hasMany(CreditNoteItem::class);
    }

    /**
     * The catalog honorario the line came from, if any.
     *
     * @return BelongsTo<Fee, $this>
     */
    public function fee(): BelongsTo
    {
        return $this->belongsTo(Fee::class);
    }

    /**
     * Get the product for the item.
     *
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
