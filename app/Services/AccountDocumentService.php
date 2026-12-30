<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\Producer;
use App\Models\RemitoPriceUpdate;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Support\AmountInWords;
use App\Support\Pricing;
use App\Support\Quantity;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Data for the printable documents (remito and account statement PDFs). In the remito, sale prices
 * include VAT, so each line is shown net of VAT and the totals split exempt / net / total with VAT.
 */
class AccountDocumentService
{
    public function __construct(
        protected AccountStatementService $statements,
        protected PaymentAllocationService $allocations,
    ) {}

    /**
     * @return array{sale: Sale, lines: Collection<int, array<string, mixed>>, totals: array{exempt: float, net: float, total: float}}
     */
    public function remito(Sale $sale): array
    {
        $sale->loadMissing(['saleItems.product', 'priceUpdates.saleItem.product', 'producer']);

        $lines = $this->lines(collect([$sale]));

        return [
            'sale' => $sale,
            'lines' => $lines,
            'totals' => $this->totals($lines),
        ];
    }

    /**
     * Account statement by voucher, like a bank statement: each remito with its total and current
     * payment status, each receipt / credit note in the Haber, and the running balance. The items
     * stay in each remito's own PDF.
     *
     * @return array{producer: Producer, from: ?CarbonImmutable, to: ?CarbonImmutable, statement: array<string, mixed>, rows: Collection<int, array<string, mixed>>, openRemitos: Collection<int, Sale>}
     */
    public function statement(Producer $producer, ?CarbonImmutable $from = null, ?CarbonImmutable $to = null): array
    {
        $statement = $this->statements->statement($producer, $from, $to);

        $remitos = $producer->sales()
            ->whereIn('id', $statement['rows']->where('kind', 'remito')->pluck('id'))
            ->with('saleItems')
            ->get()
            ->keyBy('id');

        $rows = $statement['rows']->map(fn (array $row) => [
            ...$row,
            'status' => $row['kind'] === 'remito' ? $this->remitoStatus($remitos[$row['id']]) : null,
        ]);

        return [
            'producer' => $producer,
            'from' => $from,
            'to' => $to,
            'statement' => $statement,
            'rows' => $rows,
            'openRemitos' => $producer->sales()->unpaidRemitos()->get(),
        ];
    }

    /**
     * Payment receipt: amount (also in words), method, the remitos it settled with their products, and the balances.
     *
     * @return array{payment: Payment, producer: Producer, amountInWords: string, allocations: Collection<int, array<string, mixed>>, unapplied: float, balance_before: float, balance_after: float}
     */
    public function receipt(Payment $payment): array
    {
        $payment->loadMissing('producer');
        $receipt = $this->allocations->forPayment($payment);

        EloquentCollection::make($receipt['allocations']->pluck('sale'))->loadMissing('saleItems.product');

        return [
            'payment' => $payment,
            'producer' => $payment->producer,
            'amountInWords' => AmountInWords::money((float) $payment->amount),
            ...$receipt,
        ];
    }

    /**
     * Every product of the producer's remitos in the range, in the paper remito format.
     *
     * @return array{producer: Producer, from: ?CarbonImmutable, to: ?CarbonImmutable, remitos: Collection<int, Sale>, lines: Collection<int, array<string, mixed>>, totals: array{exempt: float, net: float, total: float}}
     */
    public function remitosDetail(Producer $producer, ?CarbonImmutable $from = null, ?CarbonImmutable $to = null): array
    {
        $remitos = $producer->sales()
            ->with(['saleItems.product', 'priceUpdates.saleItem.product'])
            ->where('type', 'remito')
            ->when($from, fn ($query) => $query->where('created_at', '>=', $from->startOfDay()))
            ->when($to, fn ($query) => $query->where('created_at', '<=', $to->endOfDay()))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $lines = $this->lines($remitos);

        return [
            'producer' => $producer,
            'from' => $from,
            'to' => $to,
            'remitos' => $remitos,
            'lines' => $lines,
            'totals' => $this->totals($lines),
        ];
    }

    /**
     * "Devuelto", "Pagado total", "Pago parcial: saldo $ 201,00" or "Pendiente", as of today.
     */
    protected function remitoStatus(Sale $sale): string
    {
        if ($sale->isFullyReturned()) {
            return 'Devuelto';
        }

        return match ($sale->status) {
            'pagada' => 'Pagado total',
            'parcial' => 'Pago parcial: saldo '.Pricing::moneyWithCents((float) $sale->total - (float) $sale->paid),
            default => 'Pendiente',
        };
    }

    /**
     * One printable line per sale item: code, date (of the work, for honorarios from the module), detail,
     * quantity, net unit price and net subtotal. Items sold by weight print their quantity in kg next to the price per kg. Below them, one line per
     * price update of the unpaid part, so the lines add up to the current total of the remito.
     *
     * @param  Collection<int, Sale>  $sales
     * @return Collection<int, array{code: string, date: string, voucher: string, detail: string, quantity: int|float|null, unit: string, vat: float, price: float|null, subtotal: float, gross: float}>
     */
    protected function lines(Collection $sales): Collection
    {
        return $sales->flatMap(fn (Sale $sale) => $this->itemLines($sale)->concat($this->priceUpdateLines($sale)))->values();
    }

    /**
     * "Act. precio Flok x 500 cc ($ 1.000 → $ 1.200)": prices and amount net of VAT, like the item lines.
     *
     * @return Collection<int, array<string, mixed>>
     */
    protected function priceUpdateLines(Sale $sale): Collection
    {
        return $sale->priceUpdates->sortBy('id')->map(function (RemitoPriceUpdate $update) use ($sale) {
            $item = $update->saleItem;
            $vat = (float) ($item->product?->vat_percent ?? 0);
            $net = fn (mixed $amount) => round((float) $amount / (1 + $vat / 100), 2);
            $perKg = $item->sold_by_weight ? '/kg' : '';

            return [
                'code' => $item->isFee() ? 'HON' : (string) ($item->product?->sku ?? $item->product_id),
                'date' => $update->created_at->format('d/m/Y'),
                'voucher' => $sale->voucher_number,
                'detail' => 'Act. precio '.$item->name().' ('.Pricing::money($net($update->previous_price)).$perKg.' → '.Pricing::money($net($update->new_price)).$perKg.')',
                'quantity' => null,
                'unit' => '',
                'vat' => $vat,
                'price' => null,
                'subtotal' => $net($update->amount),
                'gross' => (float) $update->amount,
            ];
        })->values();
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    protected function itemLines(Sale $sale): Collection
    {
        return $sale->saleItems->map(function (SaleItem $item) use ($sale) {
            $vat = (float) ($item->product?->vat_percent ?? 0);
            // The line subtotal is quantity x the rounded net price, so every printed line adds up
            // exactly; the total with VAT is always the real amount of the remito.
            $price = round((float) $item->unit_price / (1 + $vat / 100), 2);
            $quantity = $item->sold_by_weight ? $item->quantity / Quantity::GRAMS_PER_KG : (int) $item->quantity;

            return [
                'code' => $item->isFee() ? 'HON' : (string) ($item->product?->sku ?? $item->product_id),
                'date' => ($item->performed_on ?? $sale->created_at)->format('d/m/Y'),
                'voucher' => $sale->voucher_number,
                'detail' => $item->name(),
                'quantity' => $quantity,
                'unit' => $item->sold_by_weight ? 'kg' : '',
                'vat' => $vat,
                'price' => $price,
                'subtotal' => round($price * $quantity, 2),
                'gross' => (float) $item->subtotal,
            ];
        });
    }

    /**
     * @param  Collection<int, array{vat: float, subtotal: float, gross: float}>  $lines
     * @return array{exempt: float, net: float, total: float}
     */
    protected function totals(Collection $lines): array
    {
        return [
            'exempt' => round($lines->where('vat', 0.0)->sum('gross'), 2),
            'net' => round($lines->where('vat', '>', 0)->sum('subtotal'), 2),
            'total' => round($lines->sum('gross'), 2),
        ];
    }
}
