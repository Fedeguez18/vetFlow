<?php

namespace App\Models;

use Database\Factories\CreditNoteFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Credit to a producer's account for a reason other than a payment (bonificación, price error...).
 * It lowers the debt like a payment but no money comes in, so the cash audit ignores it. A return of goods
 * belongs to one remito: it settles that remito first and its items say what came back (and to stock).
 */
#[Fillable(['producer_id', 'sale_id', 'amount', 'reason', 'user_id'])]
class CreditNote extends Model
{
    /** @use HasFactory<CreditNoteFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
        ];
    }

    /**
     * Voucher number shown in the statement: NC-00000001.
     *
     * @return Attribute<string, never>
     */
    protected function voucherNumber(): Attribute
    {
        return Attribute::get(fn () => sprintf('NC-%08d', $this->id));
    }

    /**
     * A return of goods from a remito, not a free bonificación.
     */
    public function isReturn(): bool
    {
        return $this->sale_id !== null;
    }

    /**
     * "Devolución R-00000012: 2× Flok, 1,5 kg Balanceado · motivo" for the statement.
     */
    public function detail(): string
    {
        if (! $this->isReturn()) {
            return $this->reason;
        }

        $items = $this->items->map(fn (CreditNoteItem $item) => $item->formattedQuantity().'× '.$item->saleItem->name())->join(', ');

        return trim('Devolución '.$this->sale?->voucher_number.($items !== '' ? ": {$items}" : '')
            .($this->reason !== '' && $this->reason !== 'Devolución de mercadería' ? " · {$this->reason}" : ''));
    }

    /**
     * Get the remito the goods were returned from.
     *
     * @return BelongsTo<Sale, $this>
     */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    /**
     * The remito lines given back.
     *
     * @return HasMany<CreditNoteItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(CreditNoteItem::class);
    }

    /**
     * Get the user who issued the credit note.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the producer the credit note was issued to.
     *
     * @return BelongsTo<Producer, $this>
     */
    public function producer(): BelongsTo
    {
        return $this->belongsTo(Producer::class);
    }
}
