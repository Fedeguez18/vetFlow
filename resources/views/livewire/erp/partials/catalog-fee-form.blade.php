{{-- New or edited catalog honorario. Expects $submit (button text) and the classes and $fee of livewire.erp.fees. --}}
<form wire:submit="saveCatalogFee" class="space-y-3">
    <div class="grid grid-cols-[minmax(0,1fr)_8rem] gap-3">
        <div>
            <x-form.label for="catalogName">{{ $catalogFeeId ? 'Trabajo' : 'Nuevo trabajo' }}</x-form.label>
            <x-form.input id="catalogName" type="text" wire:model="catalogName" placeholder="Ej.: Visita a campo" maxlength="255" class="bg-white text-sm" />
            <x-form.error name="catalogName" />
        </div>
        <div>
            <x-form.label for="catalogPrice">Precio</x-form.label>
            <div class="relative">
                <span aria-hidden="true" class="pointer-events-none absolute left-3 top-2.5 text-sm text-slate-500">$</span>
                <x-form.input id="catalogPrice" type="text" inputmode="decimal" wire:model="catalogPrice" placeholder="0" autocomplete="off" class="bg-white {{ $moneyInput }}" />
            </div>
            <x-form.error name="catalogPrice" />
        </div>
    </div>

    @if ($catalogFeeId)
        <p class="text-xs text-slate-500">Si cambiás el precio, se actualizan los honorarios pendientes y la parte impaga de los remitos que lo tienen.</p>
    @endif

    <div class="flex flex-wrap items-center justify-end gap-2">
        @if ($catalogFeeId)
            @if ($fee->is_active)
                <button type="button" wire:click="deleteCatalogFee({{ $catalogFeeId }})" wire:confirm="¿Eliminar «{{ $fee->name }}» del catálogo?" class="mr-auto rounded-lg px-2.5 py-2 text-sm font-semibold text-rose-600 hover:bg-rose-50 focus:outline-none focus:ring-2 focus:ring-rose-600">Eliminar</button>
            @endif
            <button type="button" wire:click="cancelCatalogFee" class="{{ $secondary }}">Cancelar</button>
        @endif
        <button type="submit" wire:loading.attr="disabled" wire:target="saveCatalogFee" class="{{ $primary }}">{{ $submit }}</button>
    </div>
</form>
