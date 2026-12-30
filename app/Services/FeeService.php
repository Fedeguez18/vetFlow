<?php

namespace App\Services;

use App\Exceptions\CreditLimitException;
use App\Exceptions\FeeException;
use App\Models\Fee;
use App\Models\FeeCharge;
use App\Models\Producer;
use App\Models\Sale;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Honorarios module: the catalog of the veterinarian's work, the honorarios loaded to each account and
 * the remitos that send them: one per account and day of work, dated that day.
 */
class FeeService
{
    public function __construct(
        protected CheckoutService $checkout,
        protected RemitoRepricingService $repricing,
        protected PaymentAllocationService $allocations,
    ) {}

    public function createFee(string $name, float $price): Fee
    {
        return Fee::create(['name' => $name, 'price' => round($price, 2)]);
    }

    /**
     * Rename or reprice a catalog honorario. A new price also updates the unpaid remitos that carry it.
     *
     * @return int unpaid remitos updated by the new price
     */
    public function updateFee(Fee $fee, string $name, float $price, ?int $userId = null): int
    {
        $fee->update(['name' => $name, 'price' => round($price, 2), 'is_active' => true]);

        if (! $fee->wasChanged('price')) {
            return 0;
        }

        $this->repriceCharges($fee);

        return $this->repricing->syncFee($fee->id, $userId);
    }

    /**
     * Pending honorarios of the catalog honorario follow its new price, keeping the proportion of a price
     * changed by hand (a farther estancia, a discount).
     */
    protected function repriceCharges(Fee $fee): void
    {
        DB::transaction(function () use ($fee) {
            $fee->charges()->lockForUpdate()->get()->each(function (FeeCharge $charge) use ($fee) {
                $price = (float) $charge->catalog_price > 0
                    ? round((float) $charge->price * (float) $fee->price / (float) $charge->catalog_price, 2)
                    : (float) $fee->price;

                $charge->update(['price' => max($price, 0.01), 'catalog_price' => $fee->price]);
            });
        });
    }

    /**
     * Delete a catalog honorario that was never used; one used in remitos or pending honorarios gets a
     * baja instead (it stops being offered, and its remitos keep pointing to it).
     *
     * @return bool true when deleted, false when given a baja.
     */
    public function deleteFee(Fee $fee): bool
    {
        if (! $fee->saleItems()->exists() && ! $fee->charges()->exists()) {
            $fee->delete();

            return true;
        }

        $fee->update(['is_active' => false]);

        return false;
    }

    /**
     * Load a honorario to an account, from the catalog or typed by hand, with the date of the work and how
     * many times it was done. The price is the one of each.
     *
     * @throws FeeException
     */
    public function addCharge(int $producerId, ?int $feeId, string $description, float $price, CarbonImmutable $performedOn, ?int $userId = null, int $quantity = 1): FeeCharge
    {
        $producer = Producer::query()->findOrFail($producerId);

        if (! $producer->is_active) {
            throw new FeeException("La cuenta de {$producer->name} está dada de baja.");
        }

        $this->ensureValidCharge($price, $performedOn, $quantity);

        $fee = $feeId ? Fee::query()->findOrFail($feeId) : null;

        return $producer->feeCharges()->create([
            'fee_id' => $fee?->id,
            'catalog_price' => $fee?->price,
            'description' => $description,
            'quantity' => $quantity,
            'price' => round($price, 2),
            'performed_on' => $performedOn->toDateString(),
            'user_id' => $userId,
        ]);
    }

    /**
     * @throws FeeException
     */
    public function updateCharge(FeeCharge $charge, string $description, float $price, CarbonImmutable $performedOn, int $quantity = 1): FeeCharge
    {
        $this->ensureValidCharge($price, $performedOn, $quantity);

        $charge->update(['description' => $description, 'quantity' => $quantity, 'price' => round($price, 2), 'performed_on' => $performedOn->toDateString()]);

        return $charge;
    }

    public function deleteCharge(FeeCharge $charge): void
    {
        $charge->delete();
    }

    /**
     * Send the account's pending honorarios of one day in a remito dated that day: honorarios of different
     * days go in different remitos. It goes to the account like a remito of the mostrador. When the day is
     * earlier than payments or credit notes already registered, the account is settled again oldest first,
     * so those payments also reach this remito (it existed, as work done, when they came in).
     *
     * @throws FeeException
     * @throws CreditLimitException when the remito goes above the credit limit and $allowOverLimit is false.
     */
    public function remit(int $producerId, CarbonImmutable $date, ?int $userId = null, bool $allowOverLimit = false): Sale
    {
        $date = $date->startOfDay();

        if ($date->isAfter(today())) {
            throw new FeeException('La fecha del remito no puede ser posterior a hoy.');
        }

        return DB::transaction(function () use ($producerId, $date, $userId, $allowOverLimit) {
            $producer = Producer::query()->lockForUpdate()->findOrFail($producerId);
            $charges = $producer->feeCharges()->whereDate('performed_on', $date->toDateString())->orderBy('id')->lockForUpdate()->get();

            if ($charges->isEmpty()) {
                throw new FeeException("No hay honorarios pendientes del {$date->format('d/m/Y')} para {$producer->name}.");
            }

            $soldAt = $date->isToday() ? CarbonImmutable::now() : $date->setTime(23, 59, 59);

            $sale = $this->checkout->execute([], [
                'type' => 'remito',
                'producer_id' => $producer->id,
                'user_id' => $userId,
                'allow_over_limit' => $allowOverLimit,
                'sold_at' => $soldAt,
                'fees' => $charges->map(fn (FeeCharge $charge) => [
                    'description' => $charge->description,
                    'quantity' => $charge->quantity,
                    'amount' => (float) $charge->price,
                    'fee_id' => $charge->fee_id,
                    'catalog_price' => $charge->catalog_price,
                    'performed_on' => $charge->performed_on->toDateString(),
                ])->all(),
            ]);

            $producer->feeCharges()->whereKey($charges->modelKeys())->delete();

            if ($this->settledAfter($producer, $soldAt)) {
                $this->resettle($producer);
            }

            return $sale->refresh();
        });
    }

    /**
     * Whether a payment or credit note of the account came in after the given moment.
     */
    protected function settledAfter(Producer $producer, CarbonImmutable $moment): bool
    {
        return $producer->payments()->where('created_at', '>', $moment)->exists()
            || $producer->creditNotes()->where('created_at', '>', $moment)->exists();
    }

    /**
     * Apply the account's payments and credit notes again to its remitos, oldest first, and store what each
     * remito has paid. The balance doesn't change: only which remitos the money went to.
     */
    protected function resettle(Producer $producer): void
    {
        $paid = $this->allocations->paidCentsBySale($producer);

        $producer->sales()->where('type', 'remito')->lockForUpdate()->get()->each(function (Sale $sale) use ($paid) {
            $paidCents = $paid[$sale->id] ?? 0;
            $totalCents = (int) round((float) $sale->total * 100);

            $sale->update([
                'paid' => $paidCents / 100,
                'status' => match (true) {
                    $paidCents >= $totalCents => 'pagada',
                    $paidCents > 0 => 'parcial',
                    default => 'pendiente',
                },
            ]);
        });
    }

    /**
     * @throws FeeException
     */
    protected function ensureValidCharge(float $price, CarbonImmutable $performedOn, int $quantity): void
    {
        if ($quantity < 1) {
            throw new FeeException('La cantidad del honorario tiene que ser mayor a cero.');
        }

        if (round($price, 2) <= 0) {
            throw new FeeException('El precio del honorario tiene que ser mayor a cero.');
        }

        if ($performedOn->startOfDay()->isAfter(today())) {
            throw new FeeException('La fecha del honorario no puede ser posterior a hoy.');
        }
    }
}
