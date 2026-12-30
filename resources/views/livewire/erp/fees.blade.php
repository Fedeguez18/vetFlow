@use('App\Support\Pricing')

@php
    $money = fn ($amount) => Pricing::moneyWithCents($amount);
    $day = fn ($date) => $date->locale('es')->isoFormat('dddd');
    $age = fn ($date) => match ($days = (int) $date->diffInDays(today())) {
        0 => 'hoy',
        1 => 'ayer',
        default => "hace {$days} días",
    };
    $primary = 'inline-flex items-center justify-center rounded-[10px] bg-[#0F2A26] px-4 py-2.5 text-sm font-bold text-white shadow-sm hover:bg-[#1A3D37] focus:outline-none focus:ring-4 focus:ring-[#0F2A26]/20 disabled:opacity-50';
    $secondary = 'inline-flex items-center justify-center rounded-[10px] bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 ring-1 ring-slate-300 hover:bg-slate-50 focus:outline-none focus:ring-2 focus:ring-[#0F2A26]';
    $icon = 'flex size-9 items-center justify-center rounded-lg text-slate-500 focus:outline-none focus:ring-2 focus:ring-[#0F2A26]';
    $moneyInput = 'pl-7 text-right text-sm tabular-nums';
    $linkedFee = $feeId ? $this->catalog->firstWhere('id', $feeId) : null;
    $remitoCount = $this->groups->sum(fn ($group) => $group['remitos']->count());
    $activeFees = $this->catalog->where('is_active', true);
    $inactiveFees = $this->catalog->where('is_active', false);
@endphp

<div
    x-data="{
        catalog: false,
        {{-- Same reading of amounts as Pricing::parse(). --}}
        total(quantity, price) {
            let amount = String(price).replace(/[ $%]/g, '');
            if (amount.includes(',') || /^\d{1,3}(\.\d{3})+$/.test(amount)) amount = amount.replace(/\./g, '').replace(',', '.');
            const total = Number(quantity) * Number(amount);
            return total > 0 ? '$ ' + total.toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) : '$ 0,00';
        },
        added(id) {
            if (! window.matchMedia('(min-width: 64rem)').matches) return;
            document.getElementById('fee-work').focus({ preventScroll: true });
            const row = document.getElementById('charge-' + id);
            row?.scrollIntoView({ block: 'center', behavior: 'smooth' });
            row?.animate([{ backgroundColor: '#a7f3d0' }, { backgroundColor: 'transparent' }], { duration: 2000 });
        },
    }"
    x-on:charge-added.window="$nextTick(() => added($event.detail.id))"
    class="space-y-6"
>
    <header class="flex flex-wrap items-end justify-between gap-x-6 gap-y-3">
        <div>
            <h1 class="text-2xl font-bold tracking-tight text-slate-900">Honorarios</h1>
            <p class="text-sm text-slate-500">Cargá los trabajos de cada cuenta. Los de un mismo día salen juntos en un remito.</p>
        </div>
        <button type="button" x-on:click="catalog = true" class="{{ $secondary }}">Catálogo de precios</button>
    </header>

    <div class="grid gap-6 lg:grid-cols-[22rem_minmax(0,1fr)] lg:items-start">
        {{-- Load a honorario: account and date stay for the next one --}}
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm lg:sticky lg:top-32 3xl:top-22">
            <h2 class="text-lg font-semibold text-slate-900">Cargar trabajo</h2>

            <form wire:submit="addCharge" class="mt-4 space-y-4">
                <div>
                    <x-form.label for="fee-producer">Productor / estancia</x-form.label>
                    <x-form.combobox
                        id="fee-producer"
                        wire:model="producerId"
                        :options="$this->producers->map(fn ($producer) => ['id' => $producer->id, 'label' => $producer->name, 'hint' => $producer->business_name !== $producer->name ? $producer->business_name : null])->all()"
                        empty="Ninguna cuenta coincide."
                        x-on:picked="document.getElementById('fee-work').focus()"
                    >
                        <x-slot:input placeholder="Buscar cuenta…"></x-slot:input>
                    </x-form.combobox>
                    <x-form.error name="producerId" />
                </div>

                <div>
                    <x-form.label for="fee-date">Fecha del trabajo</x-form.label>
                    <div class="flex gap-2">
                        @foreach (['Hoy' => today(), 'Ayer' => today()->subDay()] as $label => $date)
                            <button
                                type="button"
                                x-on:click="$wire.performedOn = '{{ $date->toDateString() }}'"
                                x-bind:aria-pressed="$wire.performedOn === '{{ $date->toDateString() }}'"
                                x-bind:class="$wire.performedOn === '{{ $date->toDateString() }}' ? 'bg-emerald-50 text-emerald-800 ring-emerald-600' : 'text-slate-600 ring-slate-300 hover:bg-slate-50'"
                                class="rounded-[10px] px-3 text-sm font-semibold ring-1 ring-inset focus:outline-none focus:ring-2 focus:ring-[#0F2A26]"
                            >{{ $label }}</button>
                        @endforeach
                        <x-form.input id="fee-date" type="date" wire:model="performedOn" max="{{ today()->toDateString() }}" class="min-w-0 text-sm" />
                    </div>
                    <x-form.error name="performedOn" />
                </div>

                <div>
                    <x-form.label for="fee-work">Trabajo</x-form.label>
                    <x-form.combobox
                        id="fee-work"
                        free
                        wire:model="description"
                        :options="$activeFees->map(fn ($fee) => ['id' => $fee->id, 'label' => $fee->name, 'meta' => Pricing::money($fee->price)])->values()->all()"
                        x-on:picked="$wire.set('feeId', $event.detail).then(() => { document.getElementById('fee-quantity').focus(); })"
                        x-on:input="$event.target.value.trim() === '' && $wire.feeId && $wire.unlinkFee()"
                    >
                        <x-slot:input placeholder="Elegí del catálogo o escribilo"></x-slot:input>
                    </x-form.combobox>
                    <x-form.error name="description" />
                    @if ($linkedFee)
                        <p class="mt-1.5 text-xs text-slate-500">
                            Sigue el precio de catálogo de «{{ $linkedFee->name }}».
                            <button type="button" wire:click="unlinkFee" class="font-semibold text-slate-700 underline underline-offset-2 hover:text-slate-900">Usar como texto libre</button>
                        </p>
                    @endif
                </div>

                <div class="grid grid-cols-[6rem_minmax(0,1fr)] gap-3">
                    <div>
                        <x-form.label for="fee-quantity">Cantidad</x-form.label>
                        <x-form.input id="fee-quantity" type="text" inputmode="numeric" wire:model="quantity" x-on:focus="$el.select()" autocomplete="off" maxlength="5" class="text-right text-sm tabular-nums" />
                        <x-form.error name="quantity" />
                    </div>
                    <div>
                        <x-form.label for="fee-price">Precio unitario</x-form.label>
                        <div class="relative">
                            <span aria-hidden="true" class="pointer-events-none absolute left-3 top-2.5 text-sm text-slate-500">$</span>
                            <x-form.input id="fee-price" type="text" inputmode="decimal" wire:model="price" placeholder="0" autocomplete="off" class="{{ $moneyInput }}" />
                        </div>
                        <x-form.error name="price" />
                    </div>
                </div>

                <p class="flex items-baseline justify-between text-sm text-slate-500">
                    Total <strong id="fee-total" class="text-lg tabular-nums text-slate-900" x-text="total($wire.quantity, $wire.price)">$ 0,00</strong>
                </p>

                <button type="submit" wire:loading.attr="disabled" wire:target="addCharge" class="{{ $primary }} w-full">Agregar trabajo</button>
            </form>
        </section>

        {{-- Pending honorarios, grouped by account and day --}}
        <section class="min-w-0 space-y-4">
            <div class="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <h2 class="text-lg font-semibold text-slate-900">Pendientes de remitir</h2>
                    @if ($remitoCount > 0)
                        <p class="text-sm text-slate-500">
                            <strong class="tabular-nums text-slate-900">{{ $money($this->groups->sum('total')) }}</strong>
                            en {{ $remitoCount }} {{ $remitoCount === 1 ? 'remito' : 'remitos' }}
                            de {{ $this->groups->count() }} {{ $this->groups->count() === 1 ? 'cuenta' : 'cuentas' }}
                        </p>
                    @endif
                </div>
                @if ($this->groups->count() > 3 || $search !== '')
                    <input type="search" wire:model.live.debounce.250ms="search" aria-label="Buscar entre los pendientes" placeholder="Buscar cuenta…" autocomplete="off" class="w-full rounded-[10px] border border-slate-300 bg-white px-3 py-2 text-sm placeholder:text-slate-400 focus:border-[#0F2A26] focus:outline-none focus:ring-4 focus:ring-[#0F2A26]/10 sm:w-64">
                @endif
            </div>

            @forelse ($visibleGroups as $group)
                @php
                    $producer = $group['producer'];
                @endphp
                <article wire:key="group-{{ $producer->id }}" class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                    <div class="flex items-center justify-between gap-4 border-b border-slate-200 bg-slate-50 px-5 py-3">
                        <div class="min-w-0">
                            <h3 class="truncate font-semibold text-slate-900">{{ $producer->name }}</h3>
                            @if ($producer->business_name && $producer->business_name !== $producer->name)
                                <p class="truncate text-xs text-slate-500">{{ $producer->business_name }}</p>
                            @endif
                        </div>
                        @if ($group['remitos']->count() > 1)
                            <p class="shrink-0 text-right text-xs text-slate-500">
                                {{ $group['remitos']->count() }} remitos
                                <strong class="block text-sm tabular-nums text-slate-900">{{ $money($group['total']) }}</strong>
                            </p>
                        @endif
                    </div>

                    @foreach ($group['remitos'] as $remito)
                        <div wire:key="remito-{{ $remito['key'] }}" class="border-b border-slate-200 px-5 py-4 last:border-b-0">
                            <h4 class="text-sm font-semibold text-slate-900">
                                Remito del {{ $remito['date']->format('d/m/Y') }}
                                <span class="font-normal text-slate-500">· {{ $day($remito['date']) }}, {{ $age($remito['date']) }}</span>
                            </h4>

                            <ul class="mt-1 divide-y divide-slate-100">
                                @foreach ($remito['charges'] as $charge)
                                    @if ($editingChargeId === $charge->id)
                                        <li wire:key="charge-edit-{{ $charge->id }}" class="py-3">
                                            <form wire:submit="saveCharge" x-on:keydown.escape.stop="$wire.cancelEdit()" class="grid gap-3 rounded-xl bg-slate-50 p-3 grid-cols-[5.5rem_minmax(0,1fr)] sm:grid-cols-[5.5rem_minmax(0,1fr)_10rem] xl:grid-cols-[minmax(0,1fr)_5.5rem_9rem_10rem]">
                                                <div class="col-span-2 sm:col-span-3 xl:col-span-1">
                                                    <x-form.label for="edit-description">Trabajo</x-form.label>
                                                    <x-form.input id="edit-description" type="text" wire:model="editDescription" x-init="$nextTick(() => $el.focus())" maxlength="255" class="bg-white text-sm" />
                                                    <x-form.error name="editDescription" />
                                                </div>
                                                <div>
                                                    <x-form.label for="edit-quantity">Cantidad</x-form.label>
                                                    <x-form.input id="edit-quantity" type="text" inputmode="numeric" wire:model="editQuantity" x-on:focus="$el.select()" autocomplete="off" maxlength="5" class="bg-white text-right text-sm tabular-nums" />
                                                    <x-form.error name="editQuantity" />
                                                </div>
                                                <div>
                                                    <x-form.label for="edit-price">Precio unitario</x-form.label>
                                                    <div class="relative">
                                                        <span aria-hidden="true" class="pointer-events-none absolute left-3 top-2.5 text-sm text-slate-500">$</span>
                                                        <x-form.input id="edit-price" type="text" inputmode="decimal" wire:model="editPrice" autocomplete="off" class="bg-white {{ $moneyInput }}" />
                                                    </div>
                                                    <x-form.error name="editPrice" />
                                                </div>
                                                <div class="col-span-2 sm:col-span-1">
                                                    <x-form.label for="edit-date">Fecha</x-form.label>
                                                    <x-form.input id="edit-date" type="date" wire:model="editPerformedOn" max="{{ today()->toDateString() }}" class="bg-white text-sm" />
                                                    <x-form.error name="editPerformedOn" />
                                                </div>
                                                <div class="col-span-2 flex flex-wrap items-center justify-end gap-2 sm:col-span-3 xl:col-span-4">
                                                    <span class="w-full text-sm text-slate-500 sm:mr-auto sm:w-auto">Total <strong class="ml-1 tabular-nums text-slate-900" x-text="total($wire.editQuantity, $wire.editPrice)"></strong></span>
                                                    <button type="button" wire:click="cancelEdit" class="{{ $secondary }}">Cancelar</button>
                                                    <button type="submit" wire:loading.attr="disabled" wire:target="saveCharge" class="{{ $primary }}">Guardar</button>
                                                </div>
                                            </form>
                                        </li>
                                    @else
                                        <li wire:key="charge-{{ $charge->id }}" id="charge-{{ $charge->id }}" x-data="{ asking: false }" class="flex flex-wrap items-center gap-x-3 rounded-lg py-1.5 text-sm">
                                            <span class="min-w-0 flex-1 break-words text-slate-800">
                                                {{ $charge->description }}
                                                @if ($charge->fee_id === null)
                                                    <span title="No sigue los cambios de precio del catálogo" class="ml-1 whitespace-nowrap rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-semibold text-slate-600">Texto libre</span>
                                                @endif
                                                @if ($charge->quantity > 1)
                                                    <span class="block text-xs tabular-nums text-slate-500">{{ $charge->quantity }} × {{ $money($charge->price) }}</span>
                                                @endif
                                            </span>
                                            <span class="whitespace-nowrap font-medium tabular-nums text-slate-900">{{ $money($charge->subtotal()) }}</span>
                                            <span x-show="! asking" class="flex">
                                                <button type="button" wire:click="editCharge({{ $charge->id }})" title="Editar" aria-label="Editar {{ $charge->description }}" class="{{ $icon }} hover:bg-slate-100 hover:text-slate-900">
                                                    <svg aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" class="size-4"><path stroke-linecap="round" stroke-linejoin="round" d="m16.862 4.487 1.687-1.688a1.875 1.875 0 1 1 2.652 2.652L6.832 19.82a4.5 4.5 0 0 1-1.897 1.13l-2.685.8.8-2.685a4.5 4.5 0 0 1 1.13-1.897L16.863 4.487Z" /></svg>
                                                </button>
                                                <button type="button" x-ref="remove" x-on:click="asking = true; $nextTick(() => $refs.yes.focus())" title="Quitar" aria-label="Quitar {{ $charge->description }}" class="{{ $icon }} hover:bg-rose-50 hover:text-rose-600">
                                                    <svg aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" class="size-4"><path stroke-linecap="round" stroke-linejoin="round" d="m14.74 9-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 0 1-2.244 2.077H8.084a2.25 2.25 0 0 1-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 0 0-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 0 1 3.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 0 0-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 0 0-7.5 0" /></svg>
                                                </button>
                                            </span>
                                            <span x-show="asking" style="display: none" x-on:keydown.escape.stop="asking = false; $nextTick(() => $refs.remove.focus())" class="flex gap-1">
                                                <button type="button" x-ref="yes" wire:click="deleteCharge({{ $charge->id }})" class="h-9 rounded-lg bg-rose-600 px-3 text-xs font-bold text-white hover:bg-rose-700 focus:outline-none focus:ring-4 focus:ring-rose-600/25">Quitar</button>
                                                <button type="button" x-on:click="asking = false; $nextTick(() => $refs.remove.focus())" class="h-9 rounded-lg px-3 text-xs font-semibold text-slate-600 hover:bg-slate-100 focus:outline-none focus:ring-2 focus:ring-[#0F2A26]">Cancelar</button>
                                            </span>
                                        </li>
                                    @endif
                                @endforeach
                            </ul>

                            <div class="mt-2 flex flex-wrap items-center justify-between gap-3">
                                <span class="text-sm text-slate-500">Total <strong class="ml-1 text-base tabular-nums text-slate-900">{{ $money($remito['total']) }}</strong></span>
                                <button type="button" wire:click="reviewRemito({{ $producer->id }}, '{{ $remito['date']->toDateString() }}')" wire:loading.attr="disabled" class="inline-flex rounded-[10px] bg-white px-4 py-2 text-sm font-bold text-[#0F2A26] ring-1 ring-[#0F2A26] hover:bg-[#0F2A26] hover:text-white focus:outline-none focus:ring-4 focus:ring-[#0F2A26]/20 disabled:opacity-50">Generar remito</button>
                            </div>
                        </div>
                    @endforeach
                </article>
            @empty
                <div class="rounded-2xl border border-dashed border-slate-300 bg-white px-5 py-14 text-center">
                    @if ($search !== '')
                        <p class="text-sm text-slate-500">Ninguna cuenta con pendientes coincide con «{{ $search }}».</p>
                        <button type="button" wire:click="$set('search', '')" class="mt-3 text-sm font-semibold text-slate-800 underline underline-offset-2">Ver todas</button>
                    @else
                        <p class="font-semibold text-slate-800">No hay trabajos pendientes</p>
                        <p class="mx-auto mt-1 max-w-sm text-sm text-slate-500">Cargá un trabajo y va a aparecer acá, agrupado por cuenta y por día, listo para generar su remito.</p>
                    @endif
                </div>
            @endforelse
        </section>
    </div>

    {{-- Review the remito before generating it; then, the remito generated --}}
    @if ($reviewing || $this->lastSale)
        <div class="fixed inset-0 z-50 m-0 flex items-center justify-center overflow-y-auto bg-slate-900/60 p-4" x-data="{ pressedBackdrop: false }" x-on:mousedown="pressedBackdrop = $event.target === $el" x-on:click="pressedBackdrop && $event.target === $el && $wire.closeRemito()" x-on:keydown.escape.window="$wire.closeRemito()">
            @if ($reviewing)
                @php
                    $producer = $reviewing['producer'];
                    $remito = $reviewing['remito'];
                    $warning = $creditLimitWarnings[$remito['key']] ?? null;
                    $balance = fn ($amount) => $amount < 0 ? $money(-$amount).' a favor' : $money($amount);
                @endphp
                <div wire:key="remito-review" role="dialog" aria-modal="true" aria-labelledby="remito-title" x-trap="true" class="my-auto w-full max-w-md rounded-2xl bg-white p-6 shadow-xl">
                    <h2 id="remito-title" class="text-lg font-semibold text-slate-900">Generar remito</h2>
                    <p class="text-sm text-slate-500">{{ $producer->name }} · {{ $day($remito['date']) }} {{ $remito['date']->format('d/m/Y') }}</p>

                    <ul class="mt-4 max-h-52 space-y-2 overflow-y-auto text-sm">
                        @foreach ($remito['charges'] as $charge)
                            <li wire:key="review-{{ $charge->id }}" class="flex justify-between gap-4">
                                <span class="min-w-0 break-words text-slate-700">
                                    {{ $charge->description }}
                                    @if ($charge->quantity > 1)
                                        <span class="block text-xs tabular-nums text-slate-500">{{ $charge->quantity }} × {{ $money($charge->price) }}</span>
                                    @endif
                                </span>
                                <span class="shrink-0 tabular-nums text-slate-900">{{ $money($charge->subtotal()) }}</span>
                            </li>
                        @endforeach
                    </ul>
                    <p class="mt-3 flex items-baseline justify-between border-t border-slate-200 pt-3 font-semibold text-slate-900">
                        Total <span class="text-xl font-bold tabular-nums">{{ $money($remito['total']) }}</span>
                    </p>

                    <dl class="mt-4 space-y-1.5 rounded-xl bg-slate-50 p-4 text-sm">
                        <div class="flex justify-between gap-4 text-slate-600"><dt>Saldo actual de la cuenta</dt><dd class="tabular-nums">{{ $balance((float) $producer->balance) }}</dd></div>
                        <div class="flex justify-between gap-4 font-semibold text-slate-900"><dt>Saldo con este remito</dt><dd class="tabular-nums">{{ $balance((float) $producer->balance + $remito['total']) }}</dd></div>
                        @if ($producer->credit_limit !== null)
                            <div @class(['flex justify-between gap-4', 'font-semibold text-rose-700' => $producer->exceedsCreditLimit($remito['total']), 'text-slate-600' => ! $producer->exceedsCreditLimit($remito['total'])])><dt>Límite de crédito</dt><dd class="tabular-nums">{{ $money($producer->credit_limit) }}</dd></div>
                        @endif
                    </dl>

                    @if ($warning)
                        <p role="alert" class="mt-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">{{ $warning }}</p>
                    @endif

                    <div class="mt-5 flex justify-end gap-2">
                        <button type="button" wire:click="closeRemito" class="{{ $secondary }}">Cancelar</button>
                        @if ($warning)
                            <button type="button" wire:key="remit-over" wire:click="remitOverLimit({{ $producer->id }}, '{{ $remito['date']->toDateString() }}')" wire:loading.attr="disabled" class="inline-flex rounded-[10px] bg-amber-700 px-4 py-2.5 text-sm font-bold text-white hover:bg-amber-800 focus:outline-none focus:ring-4 focus:ring-amber-600/30 disabled:opacity-50">Generar igual</button>
                        @else
                            <button type="button" wire:key="remit" autofocus wire:click="remit({{ $producer->id }}, '{{ $remito['date']->toDateString() }}')" wire:loading.attr="disabled" class="{{ $primary }}">Generar remito</button>
                        @endif
                    </div>
                </div>
            @else
                <div wire:key="remito-done" role="dialog" aria-modal="true" aria-labelledby="remito-done-title" x-trap="true" class="my-auto w-full max-w-md rounded-2xl bg-white p-6 text-center shadow-xl">
                    <span class="mx-auto flex size-12 items-center justify-center rounded-full bg-emerald-100 text-emerald-700">
                        <svg aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor" class="size-6"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" /></svg>
                    </span>
                    <h2 id="remito-done-title" class="mt-3 text-lg font-semibold text-slate-900">Remito generado</h2>
                    <p class="mt-1 text-sm text-slate-600">
                        <span class="font-mono font-semibold text-slate-800">{{ $this->lastSale->voucher_number }}</span> del {{ $this->lastSale->created_at->format('d/m/Y') }}
                        por <strong class="tabular-nums text-slate-900">{{ $money($this->lastSale->total) }}</strong>,
                        en la cuenta corriente de {{ $this->lastSale->producer?->name }}.
                    </p>
                    <div class="mt-5 flex flex-col gap-2">
                        <a href="{{ route('erp.remitos.pdf', $this->lastSale) }}" target="_blank" rel="noopener" autofocus class="{{ $primary }}">Ver remito PDF</a>
                        <a href="{{ route('erp.accounts', ['productor' => $this->lastSale->producer_id]) }}" class="{{ $secondary }}">Ir a la cuenta corriente</a>
                        <button type="button" wire:click="closeRemito" class="rounded-[10px] px-4 py-2 text-sm font-semibold text-slate-600 hover:bg-slate-100 focus:outline-none focus:ring-2 focus:ring-[#0F2A26]">Seguir en Honorarios</button>
                    </div>
                </div>
            @endif
        </div>
    @endif

    {{-- Catalog drawer --}}
    <div x-show="catalog" style="display: none" x-on:keydown.escape.window="catalog = false" class="fixed inset-0 z-50 m-0">
        <div x-show="catalog" x-transition.opacity x-on:click="catalog = false" class="absolute inset-0 bg-slate-900/60"></div>
        <section x-trap="catalog" role="dialog" aria-modal="true" aria-labelledby="catalog-title" class="absolute inset-y-0 right-0 flex w-full max-w-md flex-col bg-white shadow-xl">
            <div class="flex items-start justify-between gap-4 border-b border-slate-200 px-5 py-4">
                <div>
                    <h2 id="catalog-title" class="text-lg font-semibold text-slate-900">Catálogo de precios</h2>
                    <p class="text-sm text-slate-500">Los trabajos habituales, para cargarlos sin escribir el precio.</p>
                </div>
                <button type="button" x-on:click="catalog = false" aria-label="Cerrar catálogo" class="{{ $icon }} shrink-0 hover:bg-slate-100 hover:text-slate-900">
                    <svg aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" class="size-5"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" /></svg>
                </button>
            </div>

            <div class="flex-1 overflow-y-auto">
                @if (! $catalogFeeId)
                    <div wire:key="catalog-new" class="border-b border-slate-200 bg-slate-50 px-5 py-4">
                        @include('livewire.erp.partials.catalog-fee-form', ['submit' => 'Agregar al catálogo'])
                    </div>
                @endif

                <ul class="divide-y divide-slate-100">
                    @forelse ($activeFees as $fee)
                        <li wire:key="fee-{{ $fee->id }}" class="px-5 py-2.5">
                            @if ($catalogFeeId === $fee->id)
                                @include('livewire.erp.partials.catalog-fee-form', ['submit' => 'Guardar'])
                            @else
                                <div class="flex items-center gap-3">
                                    <span class="min-w-0 flex-1 break-words text-sm font-medium text-slate-800">{{ $fee->name }}</span>
                                    <span class="whitespace-nowrap text-sm tabular-nums text-slate-900">{{ $money($fee->price) }}</span>
                                    <button type="button" wire:click="editCatalogFee({{ $fee->id }})" aria-label="Editar {{ $fee->name }}" class="h-9 rounded-lg px-2.5 text-xs font-semibold text-slate-600 hover:bg-slate-100 hover:text-slate-900 focus:outline-none focus:ring-2 focus:ring-[#0F2A26]">Editar</button>
                                </div>
                            @endif
                        </li>
                    @empty
                        <li class="px-5 py-10 text-center text-sm text-slate-500">Todavía no hay trabajos en el catálogo.</li>
                    @endforelse
                </ul>

                @if ($inactiveFees->isNotEmpty())
                    <div class="border-t border-slate-200 px-5 py-4">
                        <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Dados de baja</h3>
                        <ul class="mt-1">
                            @foreach ($inactiveFees as $fee)
                                <li wire:key="fee-{{ $fee->id }}" class="py-1.5">
                                    @if ($catalogFeeId === $fee->id)
                                        @include('livewire.erp.partials.catalog-fee-form', ['submit' => 'Reactivar'])
                                    @else
                                        <div class="flex items-center gap-3 text-sm text-slate-500">
                                            <span class="min-w-0 flex-1 break-words">{{ $fee->name }}</span>
                                            <span class="whitespace-nowrap tabular-nums">{{ $money($fee->price) }}</span>
                                            <button type="button" wire:click="editCatalogFee({{ $fee->id }})" aria-label="Reactivar {{ $fee->name }}" class="h-9 rounded-lg px-2.5 text-xs font-semibold text-slate-600 hover:bg-slate-100 hover:text-slate-900 focus:outline-none focus:ring-2 focus:ring-[#0F2A26]">Reactivar</button>
                                        </div>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </div>
        </section>
    </div>
</div>
