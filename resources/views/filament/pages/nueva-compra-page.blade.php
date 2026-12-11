<x-filament-panels::page>
@php
    $gs = fn ($n) => number_format((float) $n, 0, ',', '.');
    $cant = fn ($n) => rtrim(rtrim(number_format((float) $n, 3, ',', '.'), '0'), ',');
    $resultados = mb_strlen(trim($buscar)) >= 2 ? $this->resultados : [];
@endphp

<style>
    .nc-card { background: #fff; border: 1px solid #e6ebf2; border-radius: 1.1rem; box-shadow: 0 1px 2px rgba(15,23,42,.04); }
    .dark .nc-card { background: rgb(24 24 27); border-color: rgba(255,255,255,.1); }
    .nc-head { display: flex; gap: .7rem; align-items: center; flex-wrap: wrap; padding: 1rem 1.1rem; border-bottom: 1px solid #eef2f7; }
    .nc-head h3 { font-weight: 800; font-size: 1rem; margin-right: auto; color: #0b1b3a; }
    .dark .nc-head h3 { color: #f4f4f5; }
    .nc-buscar { position: relative; flex: 1 1 22rem; }
    .nc-buscar input { width: 100%; border: 1px solid #e2e8f0; border-radius: .8rem; padding: .65rem .9rem .65rem 2.4rem; font-size: .95rem; background: #f8fafc; outline: none; }
    .nc-buscar input:focus { border-color: #0047AB; box-shadow: 0 0 0 4px rgba(0,71,171,.12); background: #fff; }
    .nc-buscar svg { position: absolute; left: .8rem; top: 50%; translate: 0 -50%; width: 1.1rem; height: 1.1rem; color: #94a3b8; }
    .nc-res { position: absolute; z-index: 30; left: 0; right: 0; top: calc(100% + .35rem); background: #fff; border: 1px solid #e2e8f0; border-radius: .9rem; box-shadow: 0 18px 40px -18px rgba(15,23,42,.35); max-height: 22rem; overflow: auto; }
    .nc-res button { display: flex; width: 100%; gap: .8rem; align-items: center; text-align: left; padding: .6rem .9rem; border-bottom: 1px solid #f1f5f9; }
    .nc-res button:hover, .nc-res button:focus { background: #eef3fc; outline: none; }
    .nc-res .d { flex: 1; min-width: 0; } .nc-res .d b { display: block; font-size: .9rem; color: #0b1b3a; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .nc-res .d small { color: #64748b; font-size: .75rem; } .nc-res .p { text-align: right; font-size: .78rem; color: #64748b; white-space: nowrap; }
    .nc-res .vacio { padding: .9rem; font-size: .85rem; color: #64748b; }
    .nc-tabla { width: 100%; border-collapse: collapse; font-size: .88rem; }
    .nc-tabla th { text-align: left; font-size: .68rem; text-transform: uppercase; letter-spacing: .08em; color: #8b97ad; font-weight: 800; padding: .6rem .5rem; border-bottom: 1px solid #eef2f7; white-space: nowrap; }
    .nc-tabla td { padding: .45rem .5rem; border-bottom: 1px solid #f1f5f9; vertical-align: middle; }
    .nc-tabla th.n, .nc-tabla td.n { text-align: right; }
    .nc-tabla input { width: 100%; min-width: 5.5rem; border: 1px solid #e2e8f0; border-radius: .55rem; padding: .4rem .5rem; text-align: right; font-size: .88rem; background: #fff; }
    .nc-tabla input:focus { border-color: #0047AB; outline: 2px solid rgba(0,71,171,.15); }
    .nc-tabla .prod b { display: block; color: #0b1b3a; } .nc-tabla .prod small { color: #64748b; font-size: .74rem; }
    .dark .nc-tabla .prod b { color: #f4f4f5; }
    .nc-tabla .ant { display: block; font-size: .7rem; color: #b45309; text-align: right; margin-top: .15rem; white-space: nowrap; }
    .nc-tabla .quitar { color: #dc2626; font-size: .8rem; font-weight: 700; }
    .nc-tabla tr.nueva td { animation: nc-flash 1.2s ease; }
    @keyframes nc-flash { from { background: #eef3fc; } to { background: transparent; } }
    .nc-vacio { padding: 2.5rem 1rem; text-align: center; color: #64748b; font-size: .9rem; }
    .nc-pie { display: flex; align-items: center; gap: 1rem; flex-wrap: wrap; padding: 1rem 1.1rem; }
    .nc-total { margin-right: auto; } .nc-total small { display: block; font-size: .68rem; text-transform: uppercase; letter-spacing: .1em; font-weight: 800; color: #8b97ad; }
    .nc-total b { font-size: 1.8rem; font-weight: 800; letter-spacing: -.03em; color: #0b1b3a; }
    .dark .nc-total b { color: #f4f4f5; }
    .nc-scroll { overflow-x: auto; }
</style>

<div x-data="{
        enfocar() { this.$refs.buscar?.focus(); },
        init() {
            Livewire.on('compra-linea', ({ indice }) => this.$nextTick(() => {
                const fila = document.querySelector('[data-linea=\'' + indice + '\']');
                fila?.classList.remove('nueva'); void fila?.offsetWidth; fila?.classList.add('nueva');
                fila?.querySelector('input')?.select();
            }));
        }
    }" class="grid gap-5">

    {{ $this->form }}

    <div class="nc-card">
        <div class="nc-head">
            <h3>Productos ({{ count($lineas) }})</h3>
            <div class="nc-buscar" x-data="{ abierto: true }" @click.outside="abierto = false">
                <svg fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="m21 21-4.35-4.35M17 10.5a6.5 6.5 0 1 1-13 0 6.5 6.5 0 0 1 13 0Z"/></svg>
                <input type="text" x-ref="buscar" wire:model.live.debounce.300ms="buscar" @focus="abierto = true" @input="abierto = true"
                       wire:keydown.enter.prevent="agregarPrimero" @keydown.escape="abierto = false"
                       placeholder="Buscar por código, código de barras o descripción…" autocomplete="off" aria-label="Buscar producto">
                @if(mb_strlen(trim($buscar)) >= 2)
                    <div class="nc-res" x-show="abierto">
                        @forelse($resultados as $r)
                            <button type="button" wire:click="agregar('{{ $r['item'] }}')" wire:key="res-{{ $r['item'] }}">
                                <div class="d"><b>{{ $r['descr'] }}</b><small>Cód. {{ $r['item'] }}@if($r['barra']) · {{ $r['barra'] }}@endif · Stock en el depósito: {{ $cant($r['stock']) }}</small></div>
                                <div class="p">Costo {{ $gs($r['costo']) }}<br>Precio {{ $gs($r['precio3']) }}</div>
                            </button>
                        @empty
                            <div class="vacio">No encontramos “{{ $buscar }}”. Si es un producto nuevo, registralo con <b>Nuevo producto</b>.</div>
                        @endforelse
                    </div>
                @endif
            </div>
            {{ $this->nuevoProductoAction }}
        </div>

        @if(!$lineas)
            <div class="nc-vacio">Buscá los productos de la compra (o pasalos por el lector de código de barras) y agregalos acá.</div>
        @else
            <div class="nc-scroll">
                <table class="nc-tabla">
                    <thead>
                        <tr>
                            <th>Producto</th>
                            <th class="n">Cantidad</th>
                            <th class="n">Costo unit.</th>
                            <th class="n">Precio 1</th>
                            <th class="n">Precio 2</th>
                            <th class="n">Precio 3</th>
                            <th class="n">Subtotal</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($lineas as $i => $l)
                            <tr data-linea="{{ $i }}" wire:key="linea-{{ $l['item'] }}">
                                <td class="prod"><b>{{ $l['descr'] }}</b><small>Cód. {{ $l['item'] }}@if($l['barra']) · {{ $l['barra'] }}@endif @if($l['unit']) · {{ $l['unit'] }}@endif</small></td>
                                <td class="n"><input type="number" step="any" min="0" wire:model.blur="lineas.{{ $i }}.qty" @keydown.enter.prevent="$event.target.blur(); enfocar()" aria-label="Cantidad"></td>
                                <td class="n">
                                    <input type="number" step="any" min="0" wire:model.blur="lineas.{{ $i }}.costo" @keydown.enter.prevent="$event.target.blur(); enfocar()" aria-label="Costo">
                                    @if(abs((float) $l['costo'] - (float) $l['costo_ant']) > 0.009)<span class="ant">antes {{ $gs($l['costo_ant']) }}</span>@endif
                                </td>
                                @foreach(['precio1', 'precio2', 'precio3'] as $k)
                                    <td class="n"><input type="number" step="any" min="0" wire:model.blur="lineas.{{ $i }}.{{ $k }}" @keydown.enter.prevent="$event.target.blur(); enfocar()" aria-label="{{ ucfirst($k) }}"></td>
                                @endforeach
                                <td class="n"><b>{{ $gs((float) ($l['qty'] ?: 0) * (float) ($l['costo'] ?: 0)) }}</b></td>
                                <td><button type="button" class="quitar" wire:click="quitar({{ $i }})">Quitar</button></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <div class="nc-pie">
            <div class="nc-total"><small>Total de la compra</small><b>Gs. {{ $gs($this->total) }}</b></div>
            <x-filament::button size="lg" icon="heroicon-o-check" wire:click="guardar" wire:loading.attr="disabled" wire:target="guardar"
                                wire:confirm="¿Guardar la compra? El stock entra al depósito y se actualizan el costo y los precios de los productos.">
                Guardar compra
            </x-filament::button>
        </div>
    </div>
</div>

</x-filament-panels::page>
