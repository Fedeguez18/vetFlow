{{-- Shared by administración (Cuentas corrientes) and the mostrador: needs $producer, $money, $methods and
     the RegistersAccountPayments state of the component. --}}
@if ($showPaymentModal && $producer)
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 p-4" x-data="{ pressedBackdrop: false }" x-on:mousedown="pressedBackdrop = $event.target === $el" x-on:click.self="pressedBackdrop && $wire.closePaymentModal()">
        <form wire:submit="registerPayment" class="w-full max-w-md space-y-4 rounded-2xl bg-white p-6 shadow-xl">
            <div>
                <h2 class="text-lg font-semibold text-slate-900">Registrar pago / entrega a cuenta</h2>
                <p class="text-sm text-slate-500">{{ $producer->name }} · {{ $producer->hasCreditBalance() ? 'saldo a favor '.$money(-$producer->balance) : 'saldo actual '.$money($producer->balance) }}</p>
                <p class="mt-1 text-xs text-slate-400">Si paga más de lo que debe, el excedente queda a favor y se descuenta del próximo remito.</p>
            </div>

            <div>
                <div class="mb-1 flex items-baseline justify-between">
                    <label for="payment-amount" class="text-xs font-semibold uppercase tracking-wide text-slate-500">Monto</label>
                    @if ($producer->balance > 0)
                        <button type="button" wire:click="fillFullBalance" class="text-xs font-medium text-teal-700 hover:text-teal-900">Saldo total</button>
                    @endif
                </div>
                <input
                    id="payment-amount"
                    type="text"
                    inputmode="decimal"
                    wire:model.live.debounce.300ms="paymentAmount"
                    x-init="$nextTick(() => $el.focus())"
                    autocomplete="off"
                    placeholder="0,00"
                    class="w-full rounded-xl border border-slate-300 bg-slate-50 px-3 py-2.5 text-right text-2xl font-semibold tabular-nums text-slate-900 focus:border-emerald-500 focus:bg-white focus:outline-none focus:ring-4 focus:ring-emerald-500/15"
                >
                @error('paymentAmount') <p class="mt-1 text-sm text-rose-600">{{ $message }}</p> @enderror
            </div>

            <div>
                <span class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Medio de pago</span>
                <div class="grid grid-cols-2 gap-2">
                    @foreach ($methods as $key => $label)
                        <button
                            type="button"
                            wire:key="method-{{ $key }}"
                            wire:click="$set('paymentMethod', '{{ $key }}')"
                            @class([
                                'rounded-xl border-2 px-3 py-2 text-sm font-semibold transition-colors',
                                'border-emerald-500 bg-emerald-50 text-emerald-700' => $paymentMethod === $key,
                                'border-slate-200 text-slate-600 hover:border-teal-300' => $paymentMethod !== $key,
                            ])
                        >
                            {{ $label }}
                        </button>
                    @endforeach
                </div>
                @error('paymentMethod') <p class="mt-1 text-sm text-rose-600">{{ $message }}</p> @enderror
            </div>

            <div>
                <label for="payment-notes" class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Notas</label>
                <input
                    id="payment-notes"
                    type="text"
                    wire:model="paymentNotes"
                    placeholder="N° de cheque, transferencia, quién entregó…"
                    class="w-full rounded-xl border border-slate-300 bg-slate-50 px-3 py-2 text-sm text-slate-900 focus:border-emerald-500 focus:bg-white focus:outline-none focus:ring-4 focus:ring-emerald-500/15"
                >
                @error('paymentNotes') <p class="mt-1 text-sm text-rose-600">{{ $message }}</p> @enderror
            </div>

            @php($newBalance = $this->balanceAfterPayment)
            <div class="flex items-baseline justify-between rounded-xl bg-slate-900 px-4 py-3 text-white">
                <span class="text-sm text-slate-400">Saldo luego del pago</span>
                <span @class(['text-xl font-bold tabular-nums', 'text-emerald-300' => $newBalance !== null && $newBalance < 0])>
                    @if ($newBalance === null)
                        —
                    @elseif ($newBalance < 0)
                        {{ $money(-$newBalance) }} a favor
                    @else
                        {{ $money($newBalance) }}
                    @endif
                </span>
            </div>

            <div class="flex justify-end gap-2">
                <button type="button" wire:click="closePaymentModal" class="rounded-xl px-4 py-2.5 text-sm font-medium text-slate-600 hover:bg-slate-100">Cancelar</button>
                <button
                    type="submit"
                    wire:loading.attr="disabled"
                    wire:target="registerPayment"
                    class="rounded-xl bg-gradient-to-r from-emerald-500 to-teal-500 px-5 py-2.5 text-sm font-bold text-white shadow-sm hover:from-emerald-400 hover:to-teal-400 disabled:opacity-50"
                >
                    <span wire:loading.remove wire:target="registerPayment">Confirmar pago</span>
                    <span wire:loading wire:target="registerPayment">Guardando…</span>
                </button>
            </div>
        </form>
    </div>
@endif
