@use('App\Support\Pricing')

@php
    $money = fn ($amount) => Pricing::moneyWithCents($amount);
    $primary = 'whitespace-nowrap rounded-[10px] bg-[#0F2A26] px-4 py-2.5 text-sm font-bold text-white shadow-sm hover:bg-[#1A3D37] disabled:opacity-50';
    $secondary = 'whitespace-nowrap rounded-[10px] px-3 py-2.5 text-sm font-semibold text-slate-600 ring-1 ring-slate-300 hover:bg-white';
@endphp

<div class="space-y-6">
    <div>
        <h1 class="text-2xl font-bold tracking-tight text-slate-900">Honorarios</h1>
        <p class="text-sm text-slate-500">Cargá los trabajos a cada cuenta con su fecha y revisalos agrupados. Cada fecha genera su propio remito, con esa fecha.</p>
    </div>

    @if ($this->lastSale)
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-emerald-200 bg-emerald-50 px-5 py-3 text-sm text-emerald-900">
            <span>
                Remito <strong class="font-mono">{{ $this->lastSale->voucher_number }}</strong>
                del {{ $this->lastSale->created_at->format('d/m/Y') }} para {{ $this->lastSale->producer?->name }}:
                <strong>{{ $money($this->lastSale->total) }}</strong>, cargado a la cuenta corriente.
            </span>
            <a href="{{ route('erp.remitos.pdf', $this->lastSale) }}" target="_blank" rel="noopener" class="rounded-lg border border-emerald-300 bg-white px-3 py-1.5 text-xs font-semibold text-emerald-800 hover:bg-emerald-100">Ver remito PDF</a>
        </div>
    @endif

    <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_24rem] xl:items-start">
        <div class="space-y-6">
            {{-- Load a honorario --}}
            <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
                <div class="border-b border-slate-200 px-5 py-4">
                    <h2 class="text-lg font-semibold text-slate-900">Cargar honorario</h2>
                </div>

                <form wire:submit="addCharge" class="grid gap-3 px-5 py-4 md:grid-cols-2 lg:grid-cols-[minmax(0,1.2fr)_minmax(0,1fr)_minmax(0,1.4fr)_8rem_9.5rem]">
                    <div>
                        <x-form.label for="fee-producer">Productor / estancia</x-form.label>
                        <x-form.select id="fee-producer" wire:model="producerId" class="text-sm">
                            <option value="">Elegí la cuenta…</option>
                            @foreach ($this->producers as $producer)
                                <option value="{{ $producer->id }}">{{ $producer->name }}{{ $producer->business_name && $producer->business_name !== $producer->name ? ' · '.$producer->business_name : '' }}</option>
                            @endforeach
                        </x-form.select>
                        <x-form.error name="producerId" />
                    </div>

                    <div>
                        <x-form.label for="fee-catalog">Del catálogo</x-form.label>
                        <x-form.select id="fee-catalog" wire:model.live="feeId" class="text-sm">
                            <option value="">Texto libre</option>
                            @foreach ($this->catalog->where('is_active', true) as $fee)
                                <option value="{{ $fee->id }}">{{ $fee->name }} ({{ Pricing::money($fee->price) }})</option>
                            @endforeach
                        </x-form.select>
                    </div>

                    <div>
                        <x-form.label for="fee-description">Descripción</x-form.label>
                        <x-form.input id="fee-description" type="text" wire:model="description" placeholder="Ej.: Tacto rectal 120 vacas" maxlength="255" class="text-sm" />
                        <x-form.error name="description" />
                    </div>

                    <div>
                        <x-form.label for="fee-price">Precio</x-form.label>
                        <x-form.input id="fee-price" type="text" inputmode="decimal" wire:model="price" placeholder="0" autocomplete="off" class="text-right text-sm tabular-nums" />
                        <x-form.error name="price" />
                    </div>

                    <div>
                        <x-form.label for="fee-date">Fecha</x-form.label>
                        <x-form.input id="fee-date" type="date" wire:model="performedOn" max="{{ today()->toDateString() }}" class="text-sm" />
                        <x-form.error name="performedOn" />
                    </div>

                    <div class="flex justify-end md:col-span-2 lg:col-span-5">
                        <button type="submit" wire:loading.attr="disabled" wire:target="addCharge" class="{{ $primary }}">Agregar honorario</button>
                    </div>
                </form>
            </section>

            {{-- Pending honorarios, grouped by account --}}
            <section class="space-y-4">
                <div class="flex items-center justify-between">
                    <h2 class="text-lg font-semibold text-slate-900">Pendientes de remitir</h2>
                    <span class="rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-semibold text-slate-600">{{ $this->groups->count() }} {{ $this->groups->count() === 1 ? 'cuenta' : 'cuentas' }}</span>
                </div>

                @forelse ($this->groups as $group)
                    @php($producerId = $group['producer']->id)
                    <article wire:key="group-{{ $producerId }}" class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 bg-slate-50/60 px-5 py-3">
                            <div>
                                <h3 class="font-semibold text-slate-900">{{ $group['producer']->name }}</h3>
                                @if ($group['producer']->business_name && $group['producer']->business_name !== $group['producer']->name)
                                    <p class="text-xs text-slate-500">{{ $group['producer']->business_name }}</p>
                                @endif
                            </div>
                            <span class="text-sm text-slate-500">
                                {{ $group['remitos']->count() }} {{ $group['remitos']->count() === 1 ? 'remito' : 'remitos' }} por generar
                                · <strong class="tabular-nums text-slate-800">{{ $money($group['total']) }}</strong>
                            </span>
                        </div>

                        @foreach ($group['remitos'] as $remito)
                            <div wire:key="remito-{{ $remito['key'] }}" class="border-b border-slate-200 last:border-b-0">
                                <div class="flex flex-wrap items-center justify-between gap-3 px-5 pb-1 pt-3">
                                    <h4 class="text-sm font-semibold text-slate-800">
                                        Remito del {{ $remito['date']->format('d/m/Y') }}
                                    </h4>
                                    <div class="flex items-center gap-3">
                                        <span class="text-sm tabular-nums text-slate-600">Total <strong class="ml-1 text-slate-900">{{ $money($remito['total']) }}</strong></span>
                                        <button type="button" wire:click="remit({{ $producerId }}, '{{ $remito['date']->toDateString() }}')" wire:loading.attr="disabled" wire:target="remit" wire:confirm="¿Generar el remito del {{ $remito['date']->format('d/m/Y') }} de {{ $group['producer']->name }} por {{ $money($remito['total']) }}? Se carga a su cuenta corriente." class="whitespace-nowrap rounded-[10px] bg-[#0F2A26] px-3 py-2 text-xs font-bold text-white shadow-sm hover:bg-[#1A3D37] disabled:opacity-50">Generar remito</button>
                                    </div>
                                </div>

                                <table class="w-full text-sm">
                                    <thead class="text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
                                        <tr>
                                            <th class="w-40 px-5 py-2">Fecha</th>
                                            <th class="px-3 py-2">Descripción</th>
                                            <th class="w-36 px-3 py-2 text-right">Precio</th>
                                            <th class="w-40 px-5 py-2"></th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-slate-100">
                                        @foreach ($remito['charges'] as $charge)
                                            @if ($editingChargeId === $charge->id)
                                                <tr wire:key="charge-{{ $charge->id }}" class="bg-emerald-50/50 align-top">
                                                    <td class="px-5 py-2">
                                                        <x-form.input type="date" wire:model="editPerformedOn" max="{{ today()->toDateString() }}" class="py-1.5 text-sm" aria-label="Fecha" />
                                                        <x-form.error name="editPerformedOn" />
                                                    </td>
                                                    <td class="px-3 py-2">
                                                        <x-form.input type="text" wire:model="editDescription" maxlength="255" class="py-1.5 text-sm" aria-label="Descripción" />
                                                        <x-form.error name="editDescription" />
                                                    </td>
                                                    <td class="px-3 py-2">
                                                        <x-form.input type="text" inputmode="decimal" wire:model="editPrice" autocomplete="off" class="py-1.5 text-right text-sm tabular-nums" aria-label="Precio" />
                                                        <x-form.error name="editPrice" />
                                                    </td>
                                                    <td class="whitespace-nowrap px-5 py-2 text-right">
                                                        <button type="button" wire:click="saveCharge" wire:loading.attr="disabled" wire:target="saveCharge" class="rounded-lg bg-[#0F2A26] px-2.5 py-1.5 text-xs font-semibold text-white hover:bg-[#1A3D37] disabled:opacity-50">Guardar</button>
                                                        <button type="button" wire:click="cancelEdit" class="rounded-lg px-2.5 py-1.5 text-xs font-semibold text-slate-600 hover:bg-slate-100">Cancelar</button>
                                                    </td>
                                                </tr>
                                            @else
                                                <tr wire:key="charge-{{ $charge->id }}">
                                                    <td class="whitespace-nowrap px-5 py-2.5 text-slate-700">{{ $charge->performed_on->format('d/m/Y') }}</td>
                                                    <td class="px-3 py-2.5 text-slate-800">
                                                        {{ $charge->description }}
                                                        @if ($charge->fee_id === null)
                                                            <span class="ml-1 rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-semibold text-slate-500">Texto libre</span>
                                                        @endif
                                                    </td>
                                                    <td class="whitespace-nowrap px-3 py-2.5 text-right font-medium tabular-nums text-slate-800">{{ $money($charge->price) }}</td>
                                                    <td class="whitespace-nowrap px-5 py-2.5 text-right">
                                                        <button type="button" wire:click="editCharge({{ $charge->id }})" class="rounded-lg px-2.5 py-1.5 text-xs font-semibold text-slate-600 hover:bg-slate-100 hover:text-slate-900">Editar</button>
                                                        <button type="button" wire:click="deleteCharge({{ $charge->id }})" wire:confirm="¿Quitar «{{ $charge->description }}» de los honorarios pendientes?" class="rounded-lg px-2.5 py-1.5 text-xs font-semibold text-rose-600 hover:bg-rose-50">Quitar</button>
                                                    </td>
                                                </tr>
                                            @endif
                                        @endforeach
                                    </tbody>
                                </table>

                                @if (isset($creditLimitWarnings[$remito['key']]))
                                    <div class="flex flex-wrap items-center justify-between gap-3 border-t border-amber-200 bg-amber-50 px-5 py-3 text-sm text-amber-900">
                                        <span>{{ $creditLimitWarnings[$remito['key']] }}</span>
                                        <button type="button" wire:click="remitOverLimit({{ $producerId }}, '{{ $remito['date']->toDateString() }}')" wire:loading.attr="disabled" class="rounded-lg bg-amber-600 px-3 py-1.5 text-xs font-bold text-white hover:bg-amber-700 disabled:opacity-50">Generar igual</button>
                                    </div>
                                @endif
                            </div>
                        @endforeach
                    </article>
                @empty
                    <div class="rounded-2xl border border-dashed border-slate-300 bg-white px-5 py-10 text-center text-sm text-slate-500">
                        No hay honorarios pendientes. Cargá el primero arriba.
                    </div>
                @endforelse
            </section>
        </div>

        {{-- Catalog --}}
        <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
            <div class="flex items-center justify-between border-b border-slate-200 px-5 py-4">
                <h2 class="text-lg font-semibold text-slate-900">Catálogo</h2>
                <span class="rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-semibold text-slate-600">{{ $this->catalog->where('is_active', true)->count() }}</span>
            </div>

            <form wire:submit="saveCatalogFee" class="space-y-3 border-b border-slate-200 bg-slate-50/60 px-5 py-4">
                <div>
                    <x-form.label for="catalogName">{{ $catalogFeeId ? 'Editar honorario' : 'Nuevo honorario' }}</x-form.label>
                    <x-form.input id="catalogName" type="text" wire:model="catalogName" placeholder="Ej.: Visita a campo" maxlength="255" class="text-sm" />
                    <x-form.error name="catalogName" />
                </div>
                <div>
                    <x-form.label for="catalogPrice">Precio</x-form.label>
                    <x-form.input id="catalogPrice" type="text" inputmode="decimal" wire:model="catalogPrice" placeholder="0" autocomplete="off" class="text-right text-sm tabular-nums" />
                    <x-form.error name="catalogPrice" />
                </div>
                @if ($catalogFeeId)
                    <p class="text-xs text-slate-500">Si cambiás el precio, se actualizan los honorarios pendientes y la parte impaga de los remitos que lo tienen.</p>
                @endif
                <div class="flex gap-2">
                    <button type="submit" wire:loading.attr="disabled" wire:target="saveCatalogFee" class="{{ $primary }}">{{ $catalogFeeId ? 'Guardar' : 'Agregar' }}</button>
                    @if ($catalogFeeId)
                        <button type="button" wire:click="cancelCatalogFee" class="{{ $secondary }}">Cancelar</button>
                    @endif
                </div>
            </form>

            <ul class="divide-y divide-slate-100">
                @forelse ($this->catalog as $fee)
                    <li wire:key="fee-{{ $fee->id }}" @class(['flex items-center justify-between gap-3 px-5 py-3', 'bg-emerald-50/50' => $catalogFeeId === $fee->id, 'opacity-60' => ! $fee->is_active])>
                        <div class="min-w-0">
                            <p class="truncate text-sm font-medium text-slate-800">{{ $fee->name }}</p>
                            <p class="text-sm tabular-nums text-slate-500">
                                {{ $money($fee->price) }}
                                @if (! $fee->is_active)
                                    <span class="ml-1 rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-semibold text-slate-500">De baja</span>
                                @endif
                            </p>
                        </div>
                        <div class="flex shrink-0 gap-1">
                            <button type="button" wire:click="editCatalogFee({{ $fee->id }})" class="rounded-lg px-2.5 py-1.5 text-xs font-semibold text-slate-600 hover:bg-slate-100 hover:text-slate-900">{{ $fee->is_active ? 'Editar' : 'Reactivar' }}</button>
                            @if ($fee->is_active)
                                <button type="button" wire:click="deleteCatalogFee({{ $fee->id }})" wire:confirm="¿Eliminar «{{ $fee->name }}» del catálogo?" class="rounded-lg px-2.5 py-1.5 text-xs font-semibold text-rose-600 hover:bg-rose-50">Eliminar</button>
                            @endif
                        </div>
                    </li>
                @empty
                    <li class="px-5 py-8 text-center text-sm text-slate-500">Todavía no hay honorarios en el catálogo.</li>
                @endforelse
            </ul>
        </section>
    </div>
</div>
