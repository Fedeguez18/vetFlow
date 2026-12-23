<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\Sale;
use App\Models\SaleItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Throwable;

class CashAuditService
{
    /**
     * Labels of every way money can come in, for the audit breakdown.
     */
    public const METHODS = [
        'efectivo' => 'Efectivo',
        'mercado_pago' => 'Mercado Pago',
        'qr' => 'QR/Transferencia',
        'transferencia' => 'Transferencia',
        'tarjeta' => 'Tarjeta',
        'cheque' => 'Cheque',
        'cuenta_corriente' => 'Cuenta Corriente',
    ];

    /**
     * Methods that land in an account instead of the cash drawer.
     */
    public const BANK_METHODS = ['mercado_pago', 'qr', 'transferencia'];

    /**
     * The audited day: the given Y-m-d date, or today when it is empty, invalid or in the future.
     */
    public function day(string $date): CarbonImmutable
    {
        try {
            $day = $date !== '' ? CarbonImmutable::createFromFormat('!Y-m-d', $date) : null;
        } catch (Throwable) {
            $day = null;
        }

        return $day && $day->lte(today()) ? $day : CarbonImmutable::today();
    }

    /**
     * Every sale and account payment from the start of $from to the end of $to (or of $from alone), in chronological order.
     * "details" lists what was sold ("2 × Ivermectina…", "250 g × Alimento suelto") or what the payment was.
     *
     * @return Collection<int, array{key: string, id: int, time: CarbonImmutable, kind: string, voucher: string, details: list<string>, client: string, method: ?string, amount: float, collected: float, user: ?string, user_role: ?string, offline: bool, needs_review: bool, notes: ?string}>
     */
    public function entries(CarbonImmutable $from, ?CarbonImmutable $to = null): Collection
    {
        $range = [$from->startOfDay(), ($to ?? $from)->endOfDay()];

        $sales = Sale::query()->with(['producer', 'user', 'saleItems.product:id,name'])->withSum('priceUpdates', 'amount')->whereBetween('created_at', $range)->get()
            ->map(fn (Sale $sale) => [
                'key' => "sale-{$sale->id}",
                'id' => $sale->id,
                'time' => $sale->created_at->toImmutable(),
                'kind' => $sale->type,
                'voucher' => $sale->voucher_number,
                'details' => $sale->saleItems
                    ->map(fn (SaleItem $item) => $item->isFee() ? $item->name() : $item->formattedQuantity().' × '.$item->name())
                    ->all(),
                'client' => $sale->producer?->name ?? 'Consumidor final',
                'method' => $sale->type === 'remito' ? 'cuenta_corriente' : $sale->payment_method,
                // What was sold that day: later price updates of an unpaid remito don't change the audit.
                'amount' => $sale->originalTotal(),
                'collected' => $sale->type === 'remito' ? 0.0 : (float) $sale->total,
                'user' => $sale->user?->name,
                'user_role' => $sale->user?->role,
                'offline' => $sale->wasMadeOffline(),
                'needs_review' => $sale->needs_review,
                'notes' => $sale->sync_notes,
            ]);

        $payments = Payment::query()->with(['producer', 'user'])->whereBetween('created_at', $range)->get()
            ->map(fn (Payment $payment) => [
                'key' => "payment-{$payment->id}",
                'id' => $payment->id,
                'time' => $payment->created_at->toImmutable(),
                'kind' => 'cobro',
                'voucher' => sprintf('P-%08d', $payment->id),
                'details' => [trim((string) $payment->notes) ?: 'Cobro de cuenta corriente'],
                'client' => $payment->producer?->name ?? '—',
                'method' => $payment->payment_method,
                'amount' => (float) $payment->amount,
                'collected' => (float) $payment->amount,
                'user' => $payment->user?->name,
                'user_role' => $payment->user?->role,
                'offline' => false,
                'needs_review' => false,
                'notes' => null,
            ]);

        return $sales->concat($payments)->sortBy([['time', 'asc'], ['key', 'asc']])->values();
    }

    /**
     * Totals of the day: collected money split by cash/bank/method, plus voucher counts.
     * The "sales_*" ones are what was sold, whether it was charged or left on account: account payments
     * stay out because they settle remitos that already counted as sales.
     *
     * @param  Collection<int, array{kind: string, method: ?string, amount: float, collected: float}>  $entries
     * @return array{collected: float, cash: float, bank: float, vouchers: int, tickets: int, remitos: int, remitos_amount: float, payments: int, payments_amount: float, sales_other: float, sales_charged: float, sales_total: float, by_method: array<string, float>}
     */
    public function summary(Collection $entries): array
    {
        $collected = $entries->where('collected', '>', 0);
        $remitos = $entries->where('kind', 'remito');
        $payments = $entries->where('kind', 'cobro');
        $tickets = $entries->where('kind', 'contado');
        $salesCharged = $tickets->sum('amount');

        return [
            'collected' => round($collected->sum('collected'), 2),
            'cash' => round($collected->where('method', 'efectivo')->sum('collected'), 2),
            'bank' => round($collected->whereIn('method', self::BANK_METHODS)->sum('collected'), 2),
            'vouchers' => $entries->whereIn('kind', ['contado', 'remito'])->count(),
            'tickets' => $entries->where('kind', 'contado')->count(),
            'remitos' => $remitos->count(),
            'remitos_amount' => round($remitos->sum('amount'), 2),
            'payments' => $payments->count(),
            'payments_amount' => round($payments->sum('amount'), 2),
            // Old card sales and the ones without a method: they are part of sales_charged too.
            'sales_other' => round($tickets->whereNotIn('method', ['efectivo', ...self::BANK_METHODS])->sum('amount'), 2),
            'sales_charged' => round($salesCharged, 2),
            'sales_total' => round($salesCharged + $remitos->sum('amount'), 2),
            'by_method' => $collected->groupBy(fn ($entry) => $entry['method'] ?? 'sin_registrar')
                ->map(fn ($group) => round($group->sum('collected'), 2))
                ->sortDesc()
                ->all(),
        ];
    }
}
