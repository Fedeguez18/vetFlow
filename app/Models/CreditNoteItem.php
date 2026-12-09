<?php

namespace App\Models;

use Database\Factories\CreditNoteItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A remito line given back in a credit note: the quantity returned (grams for weight items), the part of it
 * that went back to stock and the amount credited for it.
 */
#[Fillable(['credit_note_id', 'sale_item_id', 'quantity', 'restocked_quantity', 'amount'])]
class CreditNoteItem extends Model
{
    /** @use HasFactory<CreditNoteItemFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'restocked_quantity' => 'integer',
            'amount' => 'decimal:2',
        ];
    }

    /**
     * "3" units or "2,5 kg", like the remito line.
     */
    public function formattedQuantity(): string
    {
        return $this->saleItem->formattedQuantity($this->quantity);
    }

    /**
     * @return BelongsTo<CreditNote, $this>
     */
    public function creditNote(): BelongsTo
    {
        return $this->belongsTo(CreditNote::class);
    }

    /**
     * @return BelongsTo<SaleItem, $this>
     */
    public function saleItem(): BelongsTo
    {
        return $this->belongsTo(SaleItem::class);
    }
}
