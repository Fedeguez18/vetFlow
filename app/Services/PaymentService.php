<?php

namespace App\Services;

use App\Exceptions\PaymentException;
use App\Models\CreditNote;
use App\Models\Payment;
use App\Models\Producer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use Illuminate\Support\Facades\DB;

class PaymentService
{
    /**
     * Reason of a return when none is typed.
     */
    public const RETURN_REASON = 'Devolución de mercadería';

    public function __construct(protected StockService $stock) {}

    /**
     * Register a full or partial payment from a producer: lower the balance and settle the
     * oldest unpaid remitos first. Whatever exceeds the debt stays as saldo a favor (negative
     * balance) and is applied to the next remito. Amounts are handled in cents to avoid rounding drift.
     * A payment taken at the mostrador carries its caja: cash ones count in that caja's arqueo.
     *
     * @throws PaymentException
     */
    public function register(int $producerId, float $amount, string $method, ?string $notes = null, ?int $userId = null, ?int $cashSessionId = null): Payment
    {
        $cents = $this->cents($amount);

        if (! array_key_exists($method, Payment::METHODS)) {
            throw new PaymentException('Elegí un medio de pago válido.');
        }

        return DB::transaction(function () use ($producerId, $cents, $method, $notes, $userId, $cashSessionId) {
            $producer = $this->lockActiveProducer($producerId);

            $payment = $producer->payments()->create([
                'amount' => $cents / 100,
                'payment_method' => $method,
                'notes' => trim((string) $notes) ?: null,
                'user_id' => $userId,
                'cash_session_id' => $cashSessionId,
            ]);

            $this->credit($producer, $cents);

            return $payment;
        });
    }

    /**
     * Issue a credit note: it lowers the debt like a payment, without money coming in.
     *
     * @throws PaymentException
     */
    public function registerCreditNote(int $producerId, float $amount, string $reason): CreditNote
    {
        $cents = $this->cents($amount);
        $reason = trim($reason);

        if ($reason === '') {
            throw new PaymentException('Indicá el motivo de la nota de crédito.');
        }

        return DB::transaction(function () use ($producerId, $cents, $reason) {
            $producer = $this->lockActiveProducer($producerId);

            $creditNote = $producer->creditNotes()->create([
                'amount' => $cents / 100,
                'reason' => $reason,
            ]);

            $this->credit($producer, $cents);

            return $creditNote;
        });
    }

    /**
     * Return goods of a remito: a credit note for their value that settles that remito first, with the
     * returned products back into stock (into the lots they left from) unless $restock is false (broken or
     * expired goods that are thrown away). Honorarios lines can be credited too, without stock. Quantities are
     * keyed by sale item id, in units or grams for weight items.
     *
     * @param  array<int, int>  $quantities
     *
     * @throws PaymentException
     */
    public function registerReturn(int $producerId, int $saleId, array $quantities, ?string $reason = null, ?int $userId = null, bool $restock = true): CreditNote
    {
        $quantities = array_filter(array_map('intval', $quantities), fn (int $quantity) => $quantity > 0);
        $reason = trim((string) $reason) ?: self::RETURN_REASON;

        if ($quantities === []) {
            throw new PaymentException('Elegí qué artículos se devuelven y cuántos.');
        }

        if (mb_strlen($reason) > 255) {
            throw new PaymentException('El motivo no puede superar los 255 caracteres.');
        }

        return DB::transaction(function () use ($producerId, $saleId, $quantities, $reason, $userId, $restock) {
            $producer = $this->lockActiveProducer($producerId);
            $sale = $producer->sales()->where('type', 'remito')->lockForUpdate()->find($saleId);

            if (! $sale) {
                throw new PaymentException('El remito no pertenece a esta cuenta.');
            }

            $sale->load(['saleItems.priceUpdates', 'saleItems.product']);
            $items = $sale->saleItems->keyBy('id');

            foreach ($quantities as $itemId => $quantity) {
                $item = $items->get($itemId);

                if (! $item) {
                    throw new PaymentException("Uno de los artículos elegidos no es del remito {$sale->voucher_number}.");
                }

                if ($quantity > $item->remainingQuantity()) {
                    throw new PaymentException("No se pueden devolver {$item->formattedQuantity($quantity)} de {$item->name()}: "
                        .($item->remainingQuantity() > 0 ? "quedan {$item->formattedQuantity($item->remainingQuantity())} sin devolver." : 'ya se devolvió todo.'));
                }
            }

            $amounts = $this->returnAmounts($sale, $quantities);
            $cents = array_sum($amounts);

            if ($cents <= 0) {
                throw new PaymentException("No queda importe del remito {$sale->voucher_number} para acreditar.");
            }

            $creditNote = $producer->creditNotes()->create([
                'sale_id' => $sale->id,
                'amount' => $cents / 100,
                'reason' => $reason,
                'user_id' => $userId,
            ]);

            $productIds = ! $restock ? collect() : $items->only(array_keys($quantities))->pluck('product_id')->filter()->unique()->sort()->values();
            $products = Product::query()->whereKey($productIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $stockReason = "Devolución {$creditNote->voucher_number} (remito {$sale->voucher_number})";

            foreach ($quantities as $itemId => $quantity) {
                /** @var SaleItem $item */
                $item = $items->get($itemId);
                $product = $restock && ! $item->isFee() ? $products->get($item->product_id) : null;

                $creditNote->items()->create([
                    'sale_item_id' => $item->id,
                    'quantity' => $quantity,
                    'restocked_quantity' => $product ? $this->stock->returnFromSale($product, $quantity, $sale, $stockReason, $userId) : 0,
                    'amount' => $amounts[$itemId] / 100,
                ]);

                $item->increment('returned_quantity', $quantity);
            }

            $this->credit($producer, $cents, $sale->id);

            return $creditNote->load('items.saleItem.product', 'sale');
        });
    }

    /**
     * Cents credited for each returned line. The remito is worth its total (with its price updates) minus what
     * earlier returns already credited; the goods given back take their share of it by their value today. Giving
     * back everything left credits exactly what is left, so a remito returned whole cancels to the cent.
     *
     * @param  array<int, int>  $quantities  by sale item id
     * @return array<int, int> cents by sale item id
     */
    public function returnAmounts(Sale $sale, array $quantities): array
    {
        $items = $sale->saleItems;
        $creditable = max(0, $this->toCents($sale->total) - $this->toCents($sale->creditNotes()->sum('amount')));
        $kept = $items->sum(fn (SaleItem $item) => $item->keptValueAt($item->currentPrice()));
        $values = [];

        foreach ($items as $item) {
            $quantity = min((int) ($quantities[$item->id] ?? 0), $item->remainingQuantity());

            if ($quantity > 0) {
                $values[$item->id] = $item->valueAt($item->currentPrice()) * $quantity / $item->quantity;
            }
        }

        if ($values === []) {
            return [];
        }

        $everything = $items->every(fn (SaleItem $item) => (int) ($quantities[$item->id] ?? 0) >= $item->remainingQuantity());
        $selected = array_sum($values);
        $total = $everything ? $creditable : ($kept > 0 ? min($creditable, (int) round($creditable * $selected / $kept)) : 0);

        $amounts = [];
        $left = $total;
        $last = array_key_last($values);

        foreach ($values as $itemId => $value) {
            $amounts[$itemId] = $itemId === $last ? $left : ($selected > 0 ? (int) round($total * $value / $selected) : 0);
            $left -= $amounts[$itemId];
        }

        return $amounts;
    }

    /**
     * @throws PaymentException
     */
    protected function cents(float $amount): int
    {
        $cents = (int) round($amount * 100);

        if ($cents <= 0) {
            throw new PaymentException('El monto tiene que ser mayor a cero.');
        }

        return $cents;
    }

    /**
     * Lock the producer for the movement; accounts given a baja can't receive payments or credit notes.
     *
     * @throws PaymentException
     */
    protected function lockActiveProducer(int $producerId): Producer
    {
        $producer = Producer::query()->lockForUpdate()->findOrFail($producerId);

        if (! $producer->is_active) {
            throw new PaymentException("La cuenta de {$producer->name} está dada de baja. Reactivala para registrar movimientos.");
        }

        return $producer;
    }

    protected function toCents(mixed $amount): int
    {
        return (int) round((float) $amount * 100);
    }

    /**
     * Lower the (locked) producer's balance and settle their remitos with the credited cents: the given
     * remito first (the one goods were returned from), then the oldest.
     */
    protected function credit(Producer $producer, int $cents, ?int $firstSaleId = null): void
    {
        $producer->decrement('balance', $cents / 100);

        $this->settleOldestRemitos($producer, $cents, $firstSaleId);
    }

    /**
     * Apply the paid cents to the unpaid remitos, oldest first (the given one before all), marking them "parcial" or "pagada".
     */
    protected function settleOldestRemitos(Producer $producer, int $cents, ?int $firstSaleId = null): void
    {
        $remitos = $producer->sales()->unpaidRemitos()->lockForUpdate()->get()
            ->sortBy(fn (Sale $sale) => $sale->id === $firstSaleId ? 0 : 1)
            ->values();

        foreach ($remitos as $sale) {
            if ($cents <= 0) {
                break;
            }

            $totalCents = (int) round((float) $sale->total * 100);
            $paidCents = (int) round((float) $sale->paid * 100);
            $applied = min($totalCents - $paidCents, $cents);
            $paidCents += $applied;
            $cents -= $applied;

            $sale->update([
                'paid' => $paidCents / 100,
                'status' => $paidCents >= $totalCents ? 'pagada' : 'parcial',
            ]);
        }
    }
}
