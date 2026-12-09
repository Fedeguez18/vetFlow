<?php

namespace App\Services;

use App\Models\Producer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use Illuminate\Support\Facades\DB;

/**
 * Unpaid remitos follow the price of the day. When a product changes price, every unpaid remito that
 * carries it is revalued: only its pending part, because what was already paid was paid at the old price.
 * A remito of $ 1.000 with $ 500 paid whose goods go up 20% owes $ 600, not $ 700. Each line change is
 * recorded as a RemitoPriceUpdate and added to the remito total and to the producer's balance.
 * Only increases are applied: a price drop leaves the remito at what it already owes, and a later rise is
 * applied only once it goes above the price the line already carries.
 */
class RemitoRepricingService
{
    /**
     * Raise the unpaid remitos that carry the product to its current price. Lines already at that price
     * or above are left alone, so running it twice changes nothing.
     *
     * @return int remitos updated
     */
    public function syncProduct(int $productId, ?int $userId = null): int
    {
        $producerIds = Sale::query()
            ->where('type', 'remito')
            ->whereIn('status', Sale::UNPAID_STATUSES)
            ->whereHas('saleItems', fn ($query) => $query->where('product_id', $productId))
            ->distinct()
            ->orderBy('producer_id')
            ->pluck('producer_id');

        $updated = 0;

        foreach ($producerIds as $producerId) {
            $updated += DB::transaction(fn () => $this->syncProducer((int) $producerId, $productId, $userId));
        }

        return $updated;
    }

    /**
     * Revalue one producer's remitos under the producer lock, the same lock payments and checkouts take
     * before touching the account.
     */
    protected function syncProducer(int $producerId, int $productId, ?int $userId): int
    {
        $producer = Producer::query()->lockForUpdate()->find($producerId);
        $price = Product::query()->whereKey($productId)->value('price');

        if (! $producer || $price === null) {
            return 0;
        }

        $remitos = $producer->sales()
            ->unpaidRemitos()
            ->whereHas('saleItems', fn ($query) => $query->where('product_id', $productId))
            ->lockForUpdate()
            ->with('saleItems.priceUpdates')
            ->get();

        $updated = 0;
        $balanceCents = 0;

        foreach ($remitos as $sale) {
            $deltaCents = $this->reprice($sale, $productId, round((float) $price, 2), $userId);

            if ($deltaCents !== null) {
                $updated++;
                $balanceCents += $deltaCents;
            }
        }

        if ($balanceCents !== 0) {
            $producer->increment('balance', $balanceCents / 100);
        }

        return $updated;
    }

    /**
     * Move the remito's pending debt by the change in value of its goods and record each line's update.
     *
     * @return int|null cents added to the debt, null when nothing changed.
     */
    protected function reprice(Sale $sale, int $productId, float $price, ?int $userId): ?int
    {
        // Goods given back in a credit note are no longer owed, so they don't follow the price.
        $changed = $sale->saleItems->filter(
            fn (SaleItem $item) => (int) $item->product_id === $productId && $item->remainingQuantity() > 0 && $price > round($item->currentPrice(), 2)
        );

        $totalCents = $this->cents($sale->total);
        $paidCents = $this->cents($sale->paid);
        $pendingCents = $totalCents - $paidCents;
        $value = $sale->saleItems->sum(fn (SaleItem $item) => $item->keptValueAt($item->currentPrice()));

        if ($changed->isEmpty() || $pendingCents <= 0 || $value <= 0) {
            return null;
        }

        $amounts = $changed->map(
            fn (SaleItem $item) => (int) round($pendingCents * ($item->keptValueAt($price) - $item->keptValueAt($item->currentPrice())) / $value)
        );

        foreach ($changed as $key => $item) {
            $sale->priceUpdates()->create([
                'producer_id' => $sale->producer_id,
                'sale_item_id' => $item->id,
                'previous_price' => $item->currentPrice(),
                'new_price' => $price,
                'amount' => $amounts[$key] / 100,
                'user_id' => $userId,
            ]);
        }

        $deltaCents = $amounts->sum();
        $totalCents += $deltaCents;

        $sale->update([
            'total' => $totalCents / 100,
            'status' => match (true) {
                $paidCents >= $totalCents => 'pagada',
                $paidCents > 0 => 'parcial',
                default => 'pendiente',
            },
        ]);

        return $deltaCents;
    }

    protected function cents(mixed $amount): int
    {
        return (int) round((float) $amount * 100);
    }
}
