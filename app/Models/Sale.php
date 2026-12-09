<?php

namespace App\Models;

use Database\Factories\SaleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['voucher_number', 'type', 'payment_method', 'producer_id', 'total', 'paid', 'status', 'user_id', 'cash_session_id', 'offline_uuid', 'synced_at', 'needs_review', 'sync_notes'])]
class Sale extends Model
{
    /** @use HasFactory<SaleFactory> */
    use HasFactory;

    /**
     * Remito statuses that still carry debt.
     */
    public const UNPAID_STATUSES = ['pendiente', 'parcial'];

    /**
     * Remitos with debt, oldest first (the order payments are applied in).
     *
     * @param  Builder<Sale>  $query
     */
    public function scopeUnpaidRemitos(Builder $query): void
    {
        $query->where('type', 'remito')
            ->whereIn('status', self::UNPAID_STATUSES)
            ->orderBy('created_at')
            ->orderBy('id');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'total' => 'decimal:2',
            'paid' => 'decimal:2',
            'synced_at' => 'datetime',
            'needs_review' => 'boolean',
        ];
    }

    /**
     * Made by the POS without internet and uploaded later.
     */
    public function wasMadeOffline(): bool
    {
        return $this->synced_at !== null;
    }

    /**
     * Get the producer for the sale.
     *
     * @return BelongsTo<Producer, $this>
     */
    public function producer(): BelongsTo
    {
        return $this->belongsTo(Producer::class);
    }

    /**
     * Get the items for the sale.
     *
     * @return HasMany<SaleItem, $this>
     */
    public function saleItems(): HasMany
    {
        return $this->hasMany(SaleItem::class);
    }

    /**
     * Credit notes that returned goods of this remito.
     *
     * @return HasMany<CreditNote, $this>
     */
    public function creditNotes(): HasMany
    {
        return $this->hasMany(CreditNote::class);
    }

    /**
     * Every line of the remito was given back in credit notes.
     */
    public function isFullyReturned(): bool
    {
        return $this->saleItems->isNotEmpty()
            && $this->saleItems->every(fn (SaleItem $item) => $item->remainingQuantity() === 0);
    }

    /**
     * Some goods of the remito were given back in credit notes.
     */
    public function hasReturns(): bool
    {
        return $this->saleItems->contains(fn (SaleItem $item) => (int) $item->returned_quantity > 0);
    }

    /**
     * Price updates applied to this remito while it was unpaid.
     *
     * @return HasMany<RemitoPriceUpdate, $this>
     */
    public function priceUpdates(): HasMany
    {
        return $this->hasMany(RemitoPriceUpdate::class);
    }

    /**
     * What the remito was worth when it was issued: the total without the later price updates.
     */
    public function originalTotal(): float
    {
        $updates = array_key_exists('price_updates_sum_amount', $this->getAttributes())
            ? $this->getAttribute('price_updates_sum_amount')
            : $this->priceUpdates->sum('amount');

        return round((float) $this->total - (float) $updates, 2);
    }

    /**
     * Get the user who made the sale.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the caja the sale was made in.
     *
     * @return BelongsTo<CashSession, $this>
     */
    public function cashSession(): BelongsTo
    {
        return $this->belongsTo(CashSession::class);
    }
}
