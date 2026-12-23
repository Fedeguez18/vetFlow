@use('App\Livewire\Erp\InventoryCatalog')
@use('App\Models\Product')
@use('App\Support\Pricing')

@php
    $money = fn ($amount) => Pricing::money($amount);
    $kpis = $this->kpis;
    $products = $this->products;

    $stockBadges = [
        'ok' => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
        'low' => 'bg-amber-50 text-amber-700 ring-amber-600/25',
        'critical' => 'bg-rose-50 text-rose-700 ring-rose-600/25',
    ];

    // Page window like "1 2 3 … 13".
    $current = $products->currentPage();
    $last = $products->lastPage();
    $pages = collect([1, $last, $current - 1, $current, $current + 1])
        ->merge($current <= 2 ? [2, 3] : [])
        ->merge($current >= $last - 1 ? [$last - 1, $last - 2] : [])
        ->filter(fn ($page) => $page >= 1 && $page <= $last)
        ->unique()
        ->sort()
        ->values();
@endphp

<div class="space-y-6">
    {{-- Page actions live here, not in the shared header, so the user and "Salir" never get pushed off screen. --}}
    <div class="flex flex-wrap items-center justify-end gap-2">
        <button
            type="button"
            x-data
            x-on:click="Livewire.dispatch('stock-import')"
            class="inline-flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-bold uppercase tracking-wide text-slate-700 shadow-sm hover:bg-slate-50"
        >
            Importar stock
        </button>
        <button
            type="button"
            x-data
            x-on:click="Livewire.dispatch('product-create')"
            class="inline-flex items-center gap-2 rounded-xl bg-emerald-500 px-4 py-2.5 text-sm font-bold uppercase tracking-wide text-white shadow-sm hover:bg-emerald-600"
        >
            Nuevo artículo
        </button>
    </div>

    {{-- KPIs --}}
    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <div class="flex items-start justify-between rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <div>
                <span class="text-[11px] font-bold uppercase tracking-wider text-slate-500">Total productos</span>
                <div class="mt-1 flex items-baseline gap-1.5">
                    <span class="text-3xl font-bold tabular-nums text-slate-900">{{ $kpis['total'] }}</span>
                    <span class="text-sm text-slate-500">artículos</span>
                </div>
                <span class="mt-1 block text-xs text-slate-400">En catálogo activo</span>
            </div>
        </div>

        <div class="flex items-start justify-between rounded-2xl border border-amber-200 bg-amber-50 p-5 shadow-sm">
            <div>
                <span class="text-[11px] font-bold uppercase tracking-wider text-amber-700">Stock crítico ≤ {{ Product::CRITICAL_STOCK }}</span>
                <div class="mt-1 flex items-baseline gap-1.5">
                    <span class="text-3xl font-bold tabular-nums text-amber-600">{{ $kpis['critical_stock'] }}</span>
                    <span class="text-sm text-amber-700/80">productos</span>
                </div>
                <span class="mt-1.5 inline-block rounded-md bg-amber-400 px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide text-amber-950">Reposición urgente</span>
            </div>
        </div>

        <div class="flex items-start justify-between rounded-2xl border border-rose-200 bg-rose-50 p-5 shadow-sm">
            <div>
                <span class="text-[11px] font-bold uppercase tracking-wider text-rose-700">Lotes por vencer ≤ 60d</span>
                <div class="mt-1 flex items-baseline gap-1.5">
                    <span class="text-3xl font-bold tabular-nums text-rose-600">{{ $kpis['expiring_lots'] }}</span>
                    <span class="text-sm text-rose-700/80">{{ $kpis['expiring_lots'] === 1 ? 'lote' : 'lotes' }}</span>
                </div>
                <span class="mt-1.5 inline-block rounded-md bg-rose-500 px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide text-white">Crítico &lt; 30 días: {{ $kpis['critical_lots'] }}</span>
            </div>
        </div>

        <div class="flex items-start justify-between rounded-2xl border border-emerald-200 bg-emerald-50 p-5 shadow-sm">
            <div>
                <span class="text-[11px] font-bold uppercase tracking-wider text-emerald-700">Caja del día</span>
                <div class="mt-1 flex items-baseline gap-1.5">
                    <span class="text-3xl font-bold tabular-nums text-emerald-800">{{ $money($kpis['cash_today']) }}</span>
                    <span class="text-xs font-semibold text-emerald-700/70">ARS</span>
                </div>
                <span class="mt-1.5 block text-[11px] font-bold uppercase tracking-wide text-emerald-700">Efectivo + Mercado Pago</span>
            </div>
        </div>
    </div>

    {{-- Table card --}}
    <div class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
        <div class="flex flex-wrap items-center gap-3 p-4">
            <div class="relative w-full sm:w-72">
                <input
                    type="search"
                    wire:model.live.debounce.300ms="search"
                    autocomplete="off"
                    placeholder="Buscar por código de barras, SKU o nombre…"
                    class="w-full rounded-xl border border-slate-200 bg-white py-2.5 pl-3 pr-3 text-sm text-slate-900 placeholder:text-slate-400 focus:border-[#0F2A26] focus:outline-none focus:ring-4 focus:ring-[#0F2A26]/10"
                >
            </div>

            <div class="flex min-w-0 flex-1 gap-1 overflow-x-auto rounded-xl border border-slate-200 p-1">
                @foreach (['' => 'Todos'] + $this->categories->pluck('name', 'id')->all() as $id => $name)
                    <button
                        type="button"
                        wire:key="chip-{{ $id ?: 'all' }}"
                        wire:click="setCategory({{ $id ?: 'null' }})"
                        @class([
                            'shrink-0 rounded-lg px-3 py-1.5 text-[11px] font-bold uppercase tracking-wide transition-colors',
                            'bg-[#0F2A26] text-white shadow-sm' => $categoryId === ($id ?: null),
                            'text-slate-500 hover:bg-slate-100 hover:text-slate-800' => $categoryId !== ($id ?: null),
                        ])
                    >{{ $name }}</button>
                @endforeach
            </div>

            <span class="text-[11px] font-bold uppercase tracking-wide text-slate-500">Registros: {{ $products->total() }}</span>

            <div class="flex items-center gap-2">
                <div x-data="{ open: false }" x-on:click.outside="open = false" class="relative">
                    <button type="button" x-on:click="open = ! open" title="Ordenar: {{ Product::SORTS[$sort] ?? '' }}" class="flex h-10 items-center justify-center rounded-xl border border-slate-200 px-3 text-sm font-semibold text-slate-600 hover:bg-slate-50">
                        Ordenar
                    </button>
                    <div x-show="open" x-transition style="display: none" class="absolute right-0 top-full z-20 mt-1 w-60 overflow-hidden rounded-xl border border-slate-200 bg-white py-1 shadow-lg">
                        @foreach (Product::SORTS as $key => $sortLabel)
                            <button type="button" wire:key="sort-{{ $key }}" x-on:click="open = false; $wire.setSort('{{ $key }}')" @class(['block w-full px-3 py-2 text-left text-sm hover:bg-slate-50', 'font-semibold text-[#0F2A26]' => $sort === $key, 'text-slate-600' => $sort !== $key])>
                                {{ $sortLabel }}
                            </button>
                        @endforeach
                    </div>
                </div>
                <a
                    href="{{ route('erp.inventory.export', array_filter(['q' => $search, 'category' => $categoryId, 'sort' => $sort])) }}"
                    title="Exportar CSV (Excel)"
                    class="flex h-10 items-center justify-center rounded-xl border border-slate-200 px-3 text-sm font-semibold text-slate-600 hover:bg-slate-50"
                >
                    Exportar CSV
                </a>
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-slate-50 text-left text-[11px] font-bold uppercase tracking-wider text-slate-500">
                    <tr>
                        <th class="px-3 2xl:px-5 py-3">Código / SKU</th>
                        <th class="px-3 2xl:px-5 py-3">Artículo / Droga</th>
                        <th class="px-3 2xl:px-5 py-3">Rubro</th>
                        <th class="whitespace-nowrap px-3 2xl:px-5 py-3 text-right">Precio costo</th>
                        @foreach (InventoryCatalog::INLINE_PERCENTS as $percentLabel)
                            <th class="whitespace-nowrap px-3 py-3 text-right">{{ $percentLabel }}</th>
                        @endforeach
                        <th class="px-3 2xl:px-5 py-3 text-right">Precio venta</th>
                        <th class="px-3 2xl:px-5 py-3 text-center">Existencias</th>
                        <th class="px-3 2xl:px-5 py-3">Vencimiento lote</th>
                        <th class="px-3 2xl:px-5 py-3">Estado alerta</th>
                        <th class="px-3 2xl:px-5 py-3 text-right">Acciones</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($products as $product)
                        @php
                            $days = $product->expiry_days;
                            $status = $product->expiry_status;
                        @endphp
                        <tr wire:key="product-{{ $product->id }}" @class(['hover:bg-slate-50/60', 'opacity-50' => ! $product->is_active])>
                            <td class="whitespace-nowrap px-3 2xl:px-5 py-4 font-mono text-xs text-slate-500">
                                <span class="block font-semibold text-slate-600">{{ $product->sku ?? '—' }}</span>
                                <span class="block">{{ $product->barcode ?? 'Sin código' }}</span>
                            </td>
                            <td class="px-3 2xl:px-5 py-4">
                                <span class="block font-bold text-slate-900">{{ $product->name }}</span>
                                @if ($product->description)
                                    <span class="block text-[11px] uppercase tracking-wide text-slate-400">{{ $product->description }}</span>
                                @endif
                                @unless ($product->is_active)
                                    <span class="mt-0.5 inline-block rounded bg-slate-200 px-1.5 text-[10px] font-semibold uppercase text-slate-600">Inactivo</span>
                                @endunless
                            </td>
                            <td class="whitespace-nowrap px-3 2xl:px-5 py-4">
                                @if ($product->category)
                                    <x-category-badge :category="$product->category" />
                                @else
                                    <span class="text-slate-400">—</span>
                                @endif
                            </td>
                            <td class="whitespace-nowrap px-3 2xl:px-5 py-4 text-right">
                                {{-- Double click to edit; Enter or leaving the field saves, Escape cancels. The key includes the stored cost so the cell is replaced when the server changes it. --}}
                                <div
                                    wire:key="cost-{{ $product->id }}-{{ $product->cost_price }}"
                                    x-data="{ editing: false, saving: false }"
                                    class="ml-auto w-28"
                                >
                                    <span
                                        x-show="! editing"
                                        x-on:dblclick="editing = true; $nextTick(() => { $refs.cost.focus(); $refs.cost.select() })"
                                        title="Doble clic para editar el costo (recalcula el precio final)"
                                        class="block cursor-text select-none rounded-lg border border-transparent px-2 py-1 text-right font-mono text-sm tabular-nums text-slate-700 hover:border-slate-200 hover:bg-white"
                                    >{{ $money($product->cost_price) }}</span>
                                    <div x-show="editing" x-cloak class="relative">
                                        <span class="pointer-events-none absolute left-2 top-1/2 -translate-y-1/2 text-xs text-slate-400">$</span>
                                        <input
                                            x-ref="cost"
                                            type="text"
                                            inputmode="decimal"
                                            autocomplete="off"
                                            value="{{ \App\Livewire\Forms\ProductForm::plain($product->cost_price) }}"
                                            x-bind:disabled="saving"
                                            x-on:keydown.enter.prevent="$el.blur()"
                                            x-on:keydown.escape.prevent="$el.value = $el.defaultValue; editing = false"
                                            x-on:blur="
                                                if (! editing) return;
                                                if ($el.value.trim() === $el.defaultValue) { editing = false; return; }
                                                saving = true;
                                                $wire.updateCost({{ $product->id }}, $el.value).then(value => {
                                                    saving = false;
                                                    if (value === null) { $el.value = $el.defaultValue; }
                                                    editing = false;
                                                });
                                            "
                                            class="w-full rounded-lg border border-[#0F2A26] bg-white py-1 pl-5 pr-2 text-right font-mono text-sm tabular-nums text-slate-900 focus:outline-none focus:ring-4 focus:ring-[#0F2A26]/10 disabled:opacity-50"
                                        >
                                    </div>
                                </div>
                            </td>
                            @foreach (InventoryCatalog::INLINE_PERCENTS as $field => $percentLabel)
                                <td class="whitespace-nowrap px-3 py-4 text-right">
                                    {{-- The key includes the stored value so the input is replaced when the server changes it. --}}
                                    <div wire:key="percent-{{ $product->id }}-{{ $field }}-{{ $product->{$field} }}" class="relative ml-auto w-20">
                                        <input
                                            type="text"
                                            inputmode="decimal"
                                            autocomplete="off"
                                            value="{{ Pricing::percent($product->{$field}) }}"
                                            title="Editar {{ $percentLabel }} (recalcula el precio final)"
                                            x-on:keydown.enter.prevent="$el.blur()"
                                            x-on:keydown.escape="$el.value = $el.defaultValue; $el.blur()"
                                            x-on:change="$wire.updatePercent({{ $product->id }}, '{{ $field }}', $el.value).then(value => $el.value = value ?? $el.defaultValue)"
                                            class="w-full rounded-lg border border-transparent bg-transparent py-1 pl-2 pr-6 text-right font-mono text-sm tabular-nums text-slate-700 hover:border-slate-200 hover:bg-white focus:border-[#0F2A26] focus:bg-white focus:outline-none focus:ring-4 focus:ring-[#0F2A26]/10"
                                        >
                                        <span class="pointer-events-none absolute right-2 top-1/2 -translate-y-1/2 text-xs text-slate-400">%</span>
                                    </div>
                                </td>
                            @endforeach
                            <td class="whitespace-nowrap px-3 2xl:px-5 py-4 text-right">
                                <span class="group relative inline-block cursor-help font-mono text-base font-bold text-slate-900">
                                    {{ $money($product->price) }}@if ($product->sold_by_weight)<span class="text-xs font-semibold text-slate-500">/kg</span>@endif
                                    <span class="pointer-events-none absolute bottom-full right-0 z-20 mb-2 hidden w-52 rounded-lg bg-slate-900 p-3 text-left font-sans text-xs font-normal text-slate-200 shadow-lg group-hover:block">
                                        <span class="flex justify-between"><span>Costo</span><span class="tabular-nums">{{ $money($product->cost_price) }}</span></span>
                                    </span>
                                </span>
                            </td>
                            <td class="whitespace-nowrap px-3 2xl:px-5 py-4 text-center">
                                @if ($product->isLoose())
                                    {{-- Loose products have no stock of their own: they are sold from their closed bags or boxes. --}}
                                    <span class="rounded-md px-2 py-1 text-[11px] font-bold uppercase tabular-nums ring-1 ring-inset {{ $stockBadges[$product->stock_status] }}" title="Se descuenta de la {{ $product->containerName() }} cerrada; al vender se abre una sola">
                                        {{ $product->bags->isEmpty() ? "Sin {$product->containerName()} vinculada" : "De la {$product->containerName()}" }}
                                    </span>
                                    @if ($product->openBagStock() > 0)
                                        <span class="mt-1 block text-[11px] text-slate-500">Abierta: {{ $product->formatLooseQuantity($product->openBagStock()) }}</span>
                                    @endif
                                @else
                                    <span class="rounded-md px-2 py-1 text-[11px] font-bold uppercase tabular-nums ring-1 ring-inset {{ $stockBadges[$product->stock_status] }}" title="Mínimo {{ $product->formatQuantity($product->min_stock) }}">Stock {{ $product->formatQuantity($product->stock) }}</span>
                                    @if ($product->bulkProduct?->openBagStock() > 0)
                                        <span class="mt-1 block text-[11px] text-slate-500">+ {{ $product->bulkProduct->formatLooseQuantity($product->bulkProduct->openBagStock()) }} abierta</span>
                                    @endif
                                @endif
                            </td>
                            <td class="whitespace-nowrap px-3 2xl:px-5 py-4 font-mono text-xs text-slate-600">
                                {{ $product->tracks_expiry && $product->nextLot ? $product->nextLot->expiration_date->format('d/m/Y') : '—' }}
                            </td>
                            <td class="whitespace-nowrap px-3 2xl:px-5 py-4">
                                @switch ($status)
                                    @case ('expired')
                                        <span class="inline-flex items-center gap-1.5 rounded-full bg-rose-600 px-3 py-1 text-[11px] font-bold uppercase tracking-wide text-white"><span class="size-1.5 rounded-full bg-white"></span>Vencido</span>
                                        @break
                                    @case ('critical')
                                        <span class="inline-flex items-center gap-1.5 rounded-full bg-rose-50 px-3 py-1 text-[11px] font-bold uppercase tracking-wide text-rose-600 ring-1 ring-inset ring-rose-200"><span class="size-1.5 rounded-full bg-rose-500"></span>Crítico: {{ $days }} {{ $days === 1 ? 'día' : 'días' }}</span>
                                        @break
                                    @case ('warning')
                                        <span class="inline-flex items-center gap-1.5 rounded-full bg-amber-50 px-3 py-1 text-[11px] font-bold uppercase tracking-wide text-amber-700 ring-1 ring-inset ring-amber-200"><span class="size-1.5 rounded-full bg-amber-500"></span>Atención: {{ $days }} días</span>
                                        @break
                                    @default
                                        <span class="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 px-3 py-1 text-[11px] font-bold uppercase tracking-wide text-emerald-700 ring-1 ring-inset ring-emerald-200"><span class="size-1.5 rounded-full bg-emerald-500"></span>Al día</span>
                                @endswitch
                            </td>
                            <td class="whitespace-nowrap px-3 2xl:px-5 py-4">
                                <div class="flex items-center justify-end gap-2">
                                    @if ($product->openBagStock() > 0)
                                        <button
                                            type="button"
                                            wire:click="finishOpenBag({{ $product->id }})"
                                            wire:confirm="¿Se terminó la {{ $product->containerName() }} abierta de «{{ $product->name }}»? Lo que figura ({{ $product->formatLooseQuantity($product->openBagStock()) }}) pasa a merma y la próxima venta abre una {{ $product->containerName() }} nueva."
                                            wire:loading.attr="disabled"
                                            wire:target="finishOpenBag({{ $product->id }})"
                                            class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-2 text-[11px] font-bold uppercase tracking-wide text-slate-600 hover:border-rose-200 hover:bg-rose-50 hover:text-rose-700 disabled:opacity-40"
                                        >
                                            Terminar {{ $product->containerName() }}
                                        </button>
                                    @endif
                                    @if ($product->canBeOpened())
                                        <button
                                            type="button"
                                            wire:click="openBag({{ $product->id }})"
                                            wire:confirm="¿Abrir una {{ $product->bulkProduct->containerName() }} de «{{ $product->name }}»? Se descuenta 1 {{ $product->bulkProduct->containerName() }} y se suman {{ $product->bulkProduct->formatLooseQuantity($product->contentsFor($product->bulkProduct)) }} al suelto."
                                            wire:loading.attr="disabled"
                                            wire:target="openBag({{ $product->id }})"
                                            @disabled($product->stock < 1)
                                            class="inline-flex items-center gap-1.5 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-[11px] font-bold uppercase tracking-wide text-amber-800 hover:border-amber-300 hover:bg-amber-100 disabled:opacity-40"
                                        >
                                            Abrir {{ $product->bulkProduct->containerName() }}
                                        </button>
                                    @endif
                                    @unless ($product->isLoose())
                                    <button
                                        type="button"
                                        wire:click="$dispatch('product-restock', { productId: {{ $product->id }} })"
                                        class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-[11px] font-bold uppercase tracking-wide text-slate-700 hover:border-emerald-300 hover:bg-emerald-50 hover:text-emerald-800"
                                    >
                                        Reponer
                                    </button>
                                    @endunless
                                    <button
                                        type="button"
                                        wire:click="$dispatch('product-edit', { productId: {{ $product->id }} })"
                                        class="rounded-lg px-2.5 py-2 text-xs font-semibold text-slate-500 hover:bg-slate-100 hover:text-slate-800"
                                    >
                                        Editar
                                    </button>
                                    @unless (! $product->is_active && $product->sale_items_exists)
                                        <button
                                            type="button"
                                            wire:click="confirmDelete({{ $product->id }})"
                                            class="rounded-lg px-2.5 py-2 text-xs font-semibold text-rose-600 hover:bg-rose-50 hover:text-rose-700"
                                        >
                                            Eliminar
                                        </button>
                                    @endunless
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ 9 + count(InventoryCatalog::INLINE_PERCENTS) }}" class="px-3 2xl:px-5 py-16 text-center text-slate-500">
                                {{ trim($search) !== '' || $categoryId ? 'No hay artículos que coincidan con el filtro.' : 'Todavía no hay artículos cargados.' }}
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 bg-slate-50/60 px-5 py-4">
            <span class="text-[11px] font-bold uppercase tracking-wide text-slate-500">
                @if ($products->total() > 0)
                    Viendo {{ $products->firstItem() }}–{{ $products->lastItem() }} de {{ $products->total() }} productos registrados
                @else
                    Sin productos
                @endif
            </span>

            @if ($last > 1)
                <nav class="flex items-center gap-1.5" aria-label="Paginación">
                    <button type="button" wire:click="previousPage" @disabled($products->onFirstPage()) class="flex size-9 items-center justify-center rounded-lg border border-slate-200 bg-white text-slate-500 hover:bg-slate-50 disabled:opacity-40">‹</button>
                    @foreach ($pages as $i => $page)
                        @if ($i > 0 && $page - $pages[$i - 1] > 1)
                            <span class="px-1 text-slate-400">…</span>
                        @endif
                        <button
                            type="button"
                            wire:key="page-{{ $page }}"
                            wire:click="gotoPage({{ $page }})"
                            @class([
                                'flex size-9 items-center justify-center rounded-lg text-sm font-semibold',
                                'bg-[#0F2A26] text-white shadow-sm' => $page === $current,
                                'border border-slate-200 bg-white text-slate-600 hover:bg-slate-50' => $page !== $current,
                            ])
                            aria-current="{{ $page === $current ? 'page' : 'false' }}"
                        >{{ $page }}</button>
                    @endforeach
                    <button type="button" wire:click="nextPage" @disabled(! $products->hasMorePages()) class="flex size-9 items-center justify-center rounded-lg border border-slate-200 bg-white text-slate-500 hover:bg-slate-50 disabled:opacity-40">›</button>
                </nav>
            @endif
        </div>
    </div>

    {{-- Delete confirmation: a product never sold goes away for good; one with sales only gets a baja. --}}
    @if ($deleting = $this->deletingProduct)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 p-4" x-data="{ pressedBackdrop: false }" x-on:keydown.escape.window="$wire.cancelDelete()" x-on:mousedown="pressedBackdrop = $event.target === $el" x-on:click.self="pressedBackdrop && $wire.cancelDelete()">
            <div class="w-full max-w-md space-y-4 rounded-2xl bg-white p-6 shadow-xl">
                <div>
                    <h2 class="text-lg font-bold text-slate-900">{{ $deleting->sale_items_exists ? 'Dar de baja' : 'Eliminar' }} «{{ $deleting->name }}»</h2>
                    <p class="mt-1 text-sm text-slate-500">
                        Stock actual: <span class="font-semibold text-slate-700">{{ $deleting->formatQuantity($deleting->stock) }}</span>@if ($deleting->lots_count > 0) en {{ $deleting->lots_count }} {{ $deleting->lots_count === 1 ? 'lote' : 'lotes' }}@endif.
                    </p>
                </div>

                @if ($deleting->sale_items_exists)
                    <div class="rounded-xl bg-amber-50 px-4 py-3 text-sm text-amber-800">
                        Este artículo figura en ventas, así que no se puede borrar sin romper los remitos, tickets y la auditoría de caja.
                        Se va a <span class="font-semibold">dar de baja</span>: deja de aparecer en el POS y en los totales, y conserva su historial. Podés reactivarlo desde "Editar".
                    </div>
                @else
                    <div class="rounded-xl bg-rose-50 px-4 py-3 text-sm text-rose-800">
                        Se va a <span class="font-semibold">eliminar definitivamente</span> el artículo con su stock, lotes, movimientos e historial de precios. Esta acción no se puede deshacer.
                    </div>
                    @if ($deleting->bags()->exists())
                        <p class="text-sm text-amber-700">Hay {{ $deleting->containerName() }}s cerradas que se abren en este suelto: van a quedar sin suelto vinculado.</p>
                    @endif
                @endif

                <div class="flex justify-end gap-2 pt-1">
                    <button type="button" wire:click="cancelDelete" class="rounded-[10px] px-4 py-2.5 text-sm font-medium text-slate-600 hover:bg-slate-100">Cancelar</button>
                    <button
                        type="button"
                        wire:click="deleteProduct"
                        wire:loading.attr="disabled"
                        wire:target="deleteProduct"
                        class="rounded-[10px] bg-rose-600 px-5 py-2.5 text-sm font-bold text-white shadow-sm hover:bg-rose-700 disabled:opacity-50"
                    >
                        Confirmar
                    </button>
                </div>
            </div>
        </div>
    @endif

    <livewire:product-editor />
    <livewire:restock-modal />
    <livewire:stock-import-modal />
</div>
