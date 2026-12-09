<?php

namespace App\Models;

use Database\Factories\PaymentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['producer_id', 'amount', 'payment_method', 'notes', 'user_id', 'cash_session_id'])]
class Payment extends Model
{
    /** @use HasFactory<PaymentFactory> */
    use HasFactory;

    /**
     * Ways a producer can pay their account. There is no posnet: cards go through Mercado Pago.
     */
    public const METHODS = [
        'efectivo' => 'Efectivo',
        'mercado_pago' => 'Mercado Pago',
        'transferencia' => 'Transferencia',
        'cheque' => 'Cheque',
    ];

    /**
     * Methods no longer offered that older payments were registered with.
     */
    public const RETIRED_METHODS = [
        'tarjeta' => 'Tarjeta',
    ];

    /**
     * Label of the method a payment was made with, including the retired ones.
     */
    public static function methodLabel(?string $method): string
    {
        return self::METHODS[$method] ?? self::RETIRED_METHODS[$method] ?? (string) $method;
    }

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
     * Receipt number: P-00000001.
     *
     * @return Attribute<string, never>
     */
    protected function voucherNumber(): Attribute
    {
        return Attribute::get(fn () => sprintf('P-%08d', $this->id));
    }

    /**
     * Get the producer that made the payment.
     *
     * @return BelongsTo<Producer, $this>
     */
    public function producer(): BelongsTo
    {
        return $this->belongsTo(Producer::class);
    }

    /**
     * Get the user who registered the payment.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The caja of the mostrador where the payment was taken (none when registered in administración).
     *
     * @return BelongsTo<CashSession, $this>
     */
    public function cashSession(): BelongsTo
    {
        return $this->belongsTo(CashSession::class);
    }
}
