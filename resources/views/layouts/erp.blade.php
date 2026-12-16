<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <title>{{ isset($title) ? $title.' · veteFlow' : 'veteFlow' }}</title>

    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=instrument-sans:400,500,600,700" rel="stylesheet" />

    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
</head>
<body class="min-h-full bg-[#F4F6F5] font-sans text-slate-800 antialiased">
    @php
        $user = auth()->user();
        // Sellers only reach this layout through their profile: no ERP tabs for them.
        $tabs = $user?->can('admin') ? [
            ['label' => 'Inventario & Lotes', 'route' => 'erp.inventory'],
            ['label' => 'Cuentas Corrientes & Remitos', 'route' => 'erp.accounts'],
            ['label' => ($pendingFees = \App\Models\FeeCharge::query()->distinct()->count('producer_id')) ? "Honorarios ({$pendingFees})" : 'Honorarios', 'route' => 'erp.fees'],
            ['label' => 'Auditoría & Caja', 'route' => 'erp.audit'],
            ['label' => 'Proveedores', 'route' => 'erp.suppliers'],
            ['label' => 'Rubros', 'route' => 'erp.categories'],
            ['label' => 'Usuarios', 'route' => 'erp.users'],
            ['label' => ($pendingLabels = \App\Models\BarcodeLabel::sum('copies')) ? "Etiquetas ({$pendingLabels})" : 'Etiquetas', 'route' => 'erp.labels'],
        ] : [];
    @endphp

    {{-- Terminal Gestión (PC 2): inventario, cuentas corrientes y auditoría. --}}
    <header class="sticky top-0 z-40 border-b border-slate-200 bg-white">
        <div class="flex min-h-16 w-full flex-wrap items-center justify-between gap-x-4 gap-y-2 px-4 py-2 sm:px-6 3xl:flex-nowrap">
            <div class="flex shrink-0 items-center gap-3">
                <a href="{{ $tabs ? route('erp.inventory') : route('pos.desk') }}" class="flex items-center gap-2">
                    <x-logo-mark class="size-8" />
                    <span class="text-lg font-bold tracking-tight text-slate-900">vete<span class="text-emerald-600">Flow</span></span>
                </a>

                <span class="hidden items-center gap-1.5 rounded-full bg-sky-50 px-2.5 py-1 text-[11px] font-semibold uppercase tracking-wide text-sky-700 ring-1 ring-sky-600/15 md:inline-flex">
                    <span class="relative inline-flex size-2 rounded-full bg-sky-500"></span>
                    Terminal Gestión (PC 2)
                </span>
            </div>

            @if ($tabs)
            <nav class="order-last flex w-full gap-1 overflow-x-auto rounded-xl bg-slate-100 p-1 3xl:order-none 3xl:w-auto 3xl:min-w-0">
                @foreach ($tabs as $tab)
                    @php($active = request()->routeIs($tab['route'], $tab['route'].'.*'))
                    <a
                        href="{{ route($tab['route']) }}"
                        @class([
                            'shrink-0 rounded-lg px-4 py-2 text-center text-sm font-semibold transition-colors',
                            'bg-[#0F2A26] text-white shadow-sm' => $active,
                            'text-slate-600 hover:bg-white hover:text-slate-900' => ! $active,
                        ])
                        aria-current="{{ $active ? 'page' : 'false' }}"
                    >
                        {{ $tab['label'] }}
                    </a>
                @endforeach
            </nav>
            @endif

            <div class="flex shrink-0 items-center gap-4">
                <a
                    href="{{ route('pos.desk') }}"
                    target="_blank"
                    class="hidden items-center gap-1 rounded-lg px-2.5 py-1.5 text-xs font-semibold text-slate-500 ring-1 ring-slate-200 hover:bg-slate-50 hover:text-slate-800 md:inline-flex"
                >
                    Abrir POS
                </a>

                <div
                    x-data="{
                        time: '--:--',
                        tick() { this.time = new Date().toLocaleTimeString('es-AR', { hour: '2-digit', minute: '2-digit', second: '2-digit' }); },
                    }"
                    x-init="tick(); setInterval(() => tick(), 1000)"
                    class="hidden font-mono text-sm font-semibold tabular-nums text-slate-500 lg:block"
                    x-text="time"
                >--:--</div>

                @if ($user)
                    <div class="flex items-center gap-2.5">
                        <a href="{{ route('profile') }}" title="Mi perfil" class="flex items-center gap-2.5 rounded-lg hover:opacity-80">
                            <div class="hidden text-right leading-tight sm:block">
                                <div class="text-[10px] font-semibold uppercase tracking-wide text-slate-400">{{ $user->role }}</div>
                                <div class="text-sm font-semibold text-slate-900">{{ $user->name }}</div>
                            </div>
                            <span class="flex size-9 items-center justify-center rounded-full bg-[#0F2A26]/10 text-sm font-bold text-[#0F2A26] ring-2 ring-white">
                                {{ \Illuminate\Support\Str::upper(\Illuminate\Support\Str::substr($user->name, 0, 1)) }}
                            </span>
                        </a>
                        <form method="POST" action="{{ route('logout') }}">
                            @csrf
                            <button type="submit" class="rounded-lg px-2.5 py-1.5 text-xs font-semibold text-slate-500 ring-1 ring-slate-200 hover:bg-slate-100 hover:text-slate-800">
                                Salir
                            </button>
                        </form>
                    </div>
                @endif

                @stack('header-actions')
            </div>
        </div>
    </header>

    <main class="w-full px-4 py-6 sm:px-6">
        {{ $slot }}
    </main>

    {{-- Toasts: $this->dispatch('toast', message: '…', type: 'success'|'error') --}}
    <div
        x-data="{
            toasts: [],
            add(detail) {
                const id = Date.now() + Math.random();
                this.toasts.push({ id, message: detail.message, type: detail.type ?? 'success' });
                setTimeout(() => this.toasts = this.toasts.filter(t => t.id !== id), 4000);
            },
        }"
        x-on:toast.window="add($event.detail)"
        class="pointer-events-none fixed bottom-4 right-4 z-[60] flex w-full max-w-sm flex-col gap-2"
    >
        <template x-for="toast in toasts" x-bind:key="toast.id">
            <div
                x-transition.opacity
                x-bind:class="toast.type === 'error' ? 'bg-rose-600' : 'bg-[#0F2A26]'"
                class="pointer-events-auto flex items-center gap-2 rounded-xl px-4 py-3 text-sm font-medium text-white shadow-lg"
            >
                <span x-text="toast.message"></span>
            </div>
        </template>
    </div>

    @livewireScripts
</body>
</html>
