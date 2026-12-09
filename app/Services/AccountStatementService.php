<?php

namespace App\Services;

use App\Models\CreditNote;
use App\Models\Payment;
use App\Models\Producer;
use App\Models\RemitoPriceUpdate;
use App\Models\Sale;
use App\Support\Pricing;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

class AccountStatementService
{
    public function __construct(protected PaymentAllocationService $allocations) {}

    /**
     * Account statement of a producer: remitos (at their original total) and price increases of unpaid
     * remitos go to the Debe, payments, credit notes and price decreases to the Haber, with the running balance. The opening balance sums every movement before $from.
     * Rows follow what settled what, not the date: each paid remito sits right above its payment.
     *
     * @return array{opening: float, rows: Collection<int, array{key: string, id: int, time: CarbonImmutable, kind: string, voucher: string, detail: ?string, debit: float, credit: float, balance: float}>, debit: float, credit: float, closing: float}
     */
    public function statement(Producer $producer, ?CarbonImmutable $from = null, ?CarbonImmutable $to = null): array
    {
        $from = $from?->startOfDay();
        $to = $to?->endOfDay();

        $opening = $from ? $this->balanceBefore($producer, $from) : 0.0;

        $remitos = $this->remitos($producer)
            ->withSum('priceUpdates', 'amount')
            ->when($from, fn ($query) => $query->where('created_at', '>=', $from))
            ->when($to, fn ($query) => $query->where('created_at', '<=', $to))
            ->get()
            ->map(fn (Sale $sale) => $this->row('remito', $sale->id, $sale->created_at, $sale->voucher_number, null, $sale->originalTotal(), 0.0));

        $priceUpdates = $producer->remitoPriceUpdates()
            ->with(['sale:id,voucher_number', 'saleItem.product:id,name'])
            ->when($from, fn ($query) => $query->where('created_at', '>=', $from))
            ->when($to, fn ($query) => $query->where('created_at', '<=', $to))
            ->get()
            ->map(fn (RemitoPriceUpdate $update) => [
                ...$this->row('actualizacion', $update->id, $update->created_at, $update->sale->voucher_number, $this->priceUpdateDetail($update), max(0.0, (float) $update->amount), max(0.0, -(float) $update->amount)),
                'sale_id' => $update->sale_id,
            ]);

        $payments = $producer->payments()
            ->when($from, fn ($query) => $query->where('created_at', '>=', $from))
            ->when($to, fn ($query) => $query->where('created_at', '<=', $to))
            ->get()
            ->map(fn (Payment $payment) => $this->row('pago', $payment->id, $payment->created_at, sprintf('P-%08d', $payment->id), $this->paymentDetail($payment), 0.0, (float) $payment->amount));

        $creditNotes = $producer->creditNotes()
            ->with(['sale:id,voucher_number', 'items.saleItem.product:id,name'])
            ->when($from, fn ($query) => $query->where('created_at', '>=', $from))
            ->when($to, fn ($query) => $query->where('created_at', '<=', $to))
            ->get()
            ->map(fn (CreditNote $note) => $this->row('nota_credito', $note->id, $note->created_at, $note->voucher_number, $note->detail(), 0.0, (float) $note->amount));

        $cents = (int) round($opening * 100);
        $order = $this->allocations->movementOrder($producer);

        // A price update sits right below its remito.
        $rows = $remitos->concat($payments)->concat($creditNotes)->concat($priceUpdates)
            ->sortBy(fn (array $row) => [
                $order[$row['kind'] === 'actualizacion' ? "remito-{$row['sale_id']}" : $row['key']] ?? PHP_INT_MAX,
                $row['kind'] === 'actualizacion' ? 1 : 0,
                $row['time']->getTimestamp(),
                $row['id'],
            ])
            ->values()
            ->map(function (array $row) use (&$cents) {
                $cents += (int) round($row['debit'] * 100) - (int) round($row['credit'] * 100);

                return [...$row, 'balance' => round($cents / 100, 2)];
            });

        return [
            'opening' => round($opening, 2),
            'rows' => $rows,
            'debit' => round($rows->sum('debit'), 2),
            'credit' => round($rows->sum('credit'), 2),
            'closing' => round($cents / 100, 2),
        ];
    }

    protected function balanceBefore(Producer $producer, CarbonImmutable $from): float
    {
        // Remitos at their original total, and the price updates applied before the period.
        $debit = (float) $this->remitos($producer)->where('created_at', '<', $from)->sum('total')
            - (float) $producer->remitoPriceUpdates()->whereHas('sale', fn ($query) => $query->where('created_at', '<', $from))->sum('amount')
            + (float) $producer->remitoPriceUpdates()->where('created_at', '<', $from)->sum('amount');
        $credit = (float) $producer->payments()->where('created_at', '<', $from)->sum('amount')
            + (float) $producer->creditNotes()->where('created_at', '<', $from)->sum('amount');

        return round($debit - $credit, 2);
    }

    /**
     * @return HasMany<Sale, Producer>
     */
    protected function remitos(Producer $producer): HasMany
    {
        return $producer->sales()->where('type', 'remito');
    }

    /**
     * "Flok x 500 cc: $ 1.210,00 → $ 1.452,00".
     */
    protected function priceUpdateDetail(RemitoPriceUpdate $update): string
    {
        return $update->saleItem->name().': '.Pricing::moneyWithCents($update->previous_price).' → '.Pricing::moneyWithCents($update->new_price);
    }

    protected function paymentDetail(Payment $payment): string
    {
        $method = Payment::methodLabel($payment->payment_method);

        return $payment->notes ? "{$method} · {$payment->notes}" : $method;
    }

    /**
     * @return array{key: string, id: int, time: CarbonImmutable, kind: string, voucher: string, detail: ?string, debit: float, credit: float}
     */
    protected function row(string $kind, int $id, mixed $time, string $voucher, ?string $detail, float $debit, float $credit): array
    {
        return [
            'key' => "{$kind}-{$id}",
            'id' => $id,
            'time' => $time->toImmutable(),
            'kind' => $kind,
            'voucher' => $voucher,
            'detail' => $detail,
            'debit' => $debit,
            'credit' => $credit,
        ];
    }
}
