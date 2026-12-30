@props(['id', 'options', 'free' => false, 'empty' => 'Sin resultados.'])

{{--
    Searchable picker. Options: list of ['id', 'label', 'hint' => ?string, 'meta' => ?string].
    wire:model holds the id of the chosen option or, with "free", the text typed (options are suggestions).
    Choosing an option dispatches "picked" with its id.
--}}
<div
    x-data="{
        open: false,
        typing: false,
        active: -1,
        term: '',
        value: null,
        options: [],
        free: @js($free),
        plain(text) { return (text ?? '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, ''); },
        load() { this.options = JSON.parse(this.$root.dataset.options); },
        get results() {
            const words = this.typing ? this.plain(this.term).split(' ').filter(Boolean) : [];
            return this.options.filter(option => words.every(word => this.plain(option.label + ' ' + (option.hint ?? '')).includes(word)));
        },
        labelOf(id) { return this.options.find(option => option.id === Number(id))?.label ?? ''; },
        show() { this.load(); this.typing = false; this.active = -1; this.open = true; },
        type() { this.load(); this.typing = true; this.open = true; this.active = this.free ? -1 : 0; },
        move(step) {
            if (! this.open) return this.show();
            const last = this.results.length - 1;
            this.active = Math.min(Math.max(this.active + step, 0), last);
            this.$nextTick(() => this.$refs.list.querySelector('[aria-selected=true]')?.scrollIntoView({ block: 'nearest' }));
        },
        pick(option) {
            this.term = option.label;
            this.value = option.id;
            this.typing = false;
            this.open = false;
            this.$dispatch('picked', option.id);
        },
        enter(event) {
            if (! this.open || ! this.results[this.active]) return;
            event.preventDefault();
            this.pick(this.results[this.active]);
        },
        leave() {
            this.open = false;
            if (this.free) return;
            if (this.term.trim() === '') this.value = null;
            this.term = this.labelOf(this.value);
            this.typing = false;
        },
    }"
    x-init="load(); if (! free) { term = labelOf(value); $watch('value', id => { load(); term = labelOf(id); }); }"
    x-modelable="{{ $free ? 'term' : 'value' }}"
    data-options="{{ json_encode($options) }}"
    {{ $attributes->class('relative') }}
>
    <input
        id="{{ $id }}"
        type="text"
        role="combobox"
        aria-autocomplete="list"
        aria-controls="{{ $id }}-list"
        x-bind:aria-expanded="open"
        x-bind:aria-activedescendant="open && active >= 0 ? '{{ $id }}-' + active : null"
        x-model="term"
        x-on:focus="if (! free) { show(); $el.select(); }"
        x-on:click="open || show()"
        x-on:input="type()"
        x-on:blur="leave()"
        x-on:keydown.arrow-down.prevent="move(1)"
        x-on:keydown.arrow-up.prevent="move(-1)"
        x-on:keydown.enter="enter($event)"
        x-on:keydown.escape="open = false"
        autocomplete="off"
        maxlength="255"
        {{ $input->attributes->class('w-full rounded-[10px] border border-slate-300 bg-slate-50 py-2.5 pl-3 pr-9 text-sm text-slate-900 placeholder:text-slate-400 focus:border-[#0F2A26] focus:bg-white focus:outline-none focus:ring-4 focus:ring-[#0F2A26]/10') }}
    >
    <svg aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" class="pointer-events-none absolute right-3 top-3.5 size-4 text-slate-400">
        <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
    </svg>

    <div wire:ignore x-show="open && (results.length || ! free)" style="display: none" class="absolute inset-x-0 top-full z-30 mt-1 overflow-hidden rounded-[10px] border border-slate-200 bg-white shadow-lg">
        <ul id="{{ $id }}-list" x-ref="list" role="listbox" class="max-h-64 overflow-y-auto py-1 text-sm">
            <template x-for="(option, index) in results" x-bind:key="option.id">
                <li
                    role="option"
                    x-bind:id="'{{ $id }}-' + index"
                    x-bind:aria-selected="index === active"
                    x-on:mousedown.prevent="pick(option)"
                    x-on:mousemove="active = index"
                    x-bind:class="index === active && 'bg-emerald-50'"
                    class="flex cursor-pointer items-center justify-between gap-3 px-3 py-2"
                >
                    <span class="min-w-0">
                        <span class="block truncate font-medium text-slate-800" x-text="option.label"></span>
                        <span class="block truncate text-xs text-slate-500" x-show="option.hint" x-text="option.hint"></span>
                    </span>
                    <span class="shrink-0 tabular-nums text-slate-500" x-show="option.meta" x-text="option.meta"></span>
                </li>
            </template>
            <li x-show="results.length === 0" class="px-3 py-3 text-slate-500">{{ $empty }}</li>
        </ul>
    </div>
</div>
