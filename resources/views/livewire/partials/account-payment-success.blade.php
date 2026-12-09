{{-- Shared by administración (Cuentas corrientes) and the mostrador: needs $producer, $money, $paymentSuccess
     and $receiptRoute, the route that prints the receipt. --}}
@if ($paymentSuccess)
    @php($receiptUrl = route($receiptRoute, $paymentSuccess['id']))
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 p-4" x-data="{ pressedBackdrop: false }" x-on:mousedown="pressedBackdrop = $event.target === $el" x-on:click.self="pressedBackdrop && $wire.closePaymentSuccess()">
        <div role="dialog" aria-modal="true" aria-labelledby="payment-success-title" class="w-full max-w-md space-y-5 rounded-2xl bg-white p-6 text-center shadow-xl">
            <div class="mx-auto flex size-16 items-center justify-center rounded-full bg-emerald-100">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor" class="size-9 text-emerald-600">
                    <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />
                </svg>
            </div>

            <div>
                <h2 id="payment-success-title" class="text-lg font-semibold text-slate-900">Pago registrado</h2>
                <p class="text-sm text-slate-500">{{ $producer?->name }} · Recibo {{ $paymentSuccess['voucher'] }} · {{ $paymentSuccess['method'] }}</p>
            </div>

            <dl class="grid grid-cols-2 gap-3 text-left">
                <div class="rounded-xl bg-emerald-50 px-4 py-3">
                    <dt class="text-xs font-semibold uppercase tracking-wide text-emerald-700">Monto pagado</dt>
                    <dd class="text-xl font-bold tabular-nums text-emerald-800">{{ $money($paymentSuccess['amount']) }}</dd>
                </div>
                <div class="rounded-xl bg-slate-100 px-4 py-3">
                    <dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $paymentSuccess['balance'] < 0 ? 'Saldo a favor' : 'Nuevo saldo' }}</dt>
                    <dd class="text-xl font-bold tabular-nums text-slate-900">{{ $money(abs($paymentSuccess['balance'])) }}</dd>
                </div>
            </dl>

            @if ($paymentSuccess['allocations'] !== [] || $paymentSuccess['unapplied'] > 0)
                <ul class="divide-y divide-slate-100 rounded-xl border border-slate-200 text-left text-sm">
                    @foreach ($paymentSuccess['allocations'] as $allocation)
                        <li wire:key="success-allocation-{{ $loop->index }}" class="flex items-center justify-between gap-3 px-3 py-2">
                            <span class="font-mono text-slate-700">{{ $allocation['voucher'] }}</span>
                            <span class="text-right text-xs text-slate-500">
                                <span class="font-semibold tabular-nums text-slate-800">{{ $money($allocation['applied']) }}</span>
                                · {{ $allocation['pending'] > 0 ? 'quedan '.$money($allocation['pending']) : 'cancelado' }}
                            </span>
                        </li>
                    @endforeach
                    @if ($paymentSuccess['unapplied'] > 0)
                        <li class="flex items-center justify-between gap-3 px-3 py-2">
                            <span class="text-slate-700">A cuenta (saldo a favor)</span>
                            <span class="text-xs font-semibold tabular-nums text-slate-800">{{ $money($paymentSuccess['unapplied']) }}</span>
                        </li>
                    @endif
                </ul>
            @endif

            <div class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                <button type="button" wire:click="closePaymentSuccess" class="rounded-xl px-4 py-2.5 text-sm font-medium text-slate-600 hover:bg-slate-100">Cerrar</button>
                <a
                    href="{{ $receiptUrl }}"
                    target="_blank"
                    rel="noopener"
                    x-init="$nextTick(() => $el.focus())"
                    class="inline-flex items-center justify-center gap-2 rounded-xl bg-gradient-to-r from-emerald-500 to-teal-500 px-5 py-2.5 text-sm font-bold text-white shadow-sm hover:from-emerald-400 hover:to-teal-400 focus:outline-none focus:ring-4 focus:ring-emerald-500/30"
                >
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" class="size-5">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M6.72 13.829c-.24.03-.48.062-.72.096m.72-.096a42.415 42.415 0 0 1 10.56 0m-10.56 0L6.34 18m10.94-4.171c.24.03.48.062.72.096m-.72-.096L17.66 18m0 0 .229 2.523a1.125 1.125 0 0 1-1.12 1.227H7.231c-.662 0-1.18-.568-1.12-1.227L6.34 18m11.318 0h1.091A2.25 2.25 0 0 0 21 15.75V9.456c0-1.081-.768-2.015-1.837-2.175a48.055 48.055 0 0 0-1.913-.247M6.34 18H5.25A2.25 2.25 0 0 1 3 15.75V9.456c0-1.081.768-2.015 1.837-2.175a48.041 48.041 0 0 1 1.913-.247m10.5 0a48.536 48.536 0 0 0-10.5 0m10.5 0V3.375c0-.621-.504-1.125-1.125-1.125h-8.25c-.621 0-1.125.504-1.125 1.125v3.659M18 10.5h.008v.008H18V10.5Zm-3 0h.008v.008H15V10.5Z" />
                    </svg>
                    Imprimir recibo (PDF)
                </a>
            </div>
        </div>
    </div>
@endif
