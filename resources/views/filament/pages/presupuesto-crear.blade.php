{{--
    Nuevo / editar presupuesto. Celular: una columna y barra fija abajo con el total y Guardar.
    PC (≥ 1024 px): cliente y productos a la izquierda, renglones y totales a la derecha.
--}}
<x-filament-panels::page>
<style>
    .pr-grid { display:grid; gap:1rem; grid-template-columns:minmax(0,1fr); padding-bottom:5.5rem; }
    @media (min-width:1024px) { .pr-grid { grid-template-columns:minmax(0,1fr) minmax(0,1fr); padding-bottom:0; align-items:start; } .pr-lateral { position:sticky; top:5rem; } }
    .pr-card { background:white; border:1px solid #e5e7eb; border-radius:1rem; padding:1rem; }
    .dark .pr-card { background:#1f2937; border-color:#374151; }
    .pr-tit { font-size:.7rem; font-weight:800; text-transform:uppercase; letter-spacing:.06em; color:#6b7280; margin-bottom:.55rem; display:flex; align-items:center; justify-content:space-between; gap:.5rem; }
    .pr-input { width:100%; padding:.65rem .8rem; border:1.5px solid #d1d5db; border-radius:.65rem; font-size:1rem; background:white; color:#111827; outline:none; }
    .pr-input:focus { border-color:#6d28d9; box-shadow:0 0 0 3px rgba(109,40,217,.12); }
    .dark .pr-input { background:#111827; color:#f9fafb; border-color:#4b5563; }
    .pr-lista { margin-top:.4rem; border:1px solid #e5e7eb; border-radius:.65rem; overflow:hidden; max-height:20rem; overflow-y:auto; }
    .dark .pr-lista { border-color:#374151; }
    .pr-op { width:100%; display:flex; align-items:center; gap:.6rem; text-align:left; padding:.7rem .8rem; border:none; border-bottom:1px solid #f3f4f6; background:white; cursor:pointer; color:#111827; }
    .pr-op:last-child { border-bottom:none; }
    .pr-op:hover, .pr-op:focus { background:#f5f3ff; outline:none; }
    .dark .pr-op { background:#1f2937; color:#f9fafb; border-color:#374151; }
    .dark .pr-op:hover { background:#312e81; }
    .pr-chip-cli { display:flex; align-items:center; gap:.6rem; padding:.65rem .8rem; border:1.5px solid #c4b5fd; background:#f5f3ff; border-radius:.65rem; }
    .dark .pr-chip-cli { background:rgba(109,40,217,.15); border-color:#6d28d9; }
    .pr-linea { display:flex; gap:.6rem; align-items:flex-start; padding:.75rem 0; border-bottom:1px solid #f3f4f6; }
    .pr-linea:last-child { border-bottom:none; }
    .dark .pr-linea { border-color:#374151; }
    .pr-x { flex-shrink:0; width:2.1rem; height:2.1rem; border:none; border-radius:.5rem; background:#fef2f2; color:#dc2626; font-size:1.1rem; font-weight:800; cursor:pointer; }
    .pr-fila { display:flex; justify-content:space-between; align-items:center; font-size:.9rem; padding:.25rem 0; color:#374151; }
    .dark .pr-fila { color:#d1d5db; }
    .pr-guardar { width:100%; padding:.85rem; border:none; border-radius:.75rem; background:#6d28d9; color:white; font-size:1rem; font-weight:800; cursor:pointer; }
    .pr-guardar:disabled { opacity:.5; cursor:not-allowed; }
    .pr-barra { position:fixed; left:0; right:0; bottom:0; z-index:30; background:white; border-top:1px solid #e5e7eb; padding:.65rem 1rem calc(.65rem + env(safe-area-inset-bottom)); display:flex; gap:.75rem; align-items:center; box-shadow:0 -6px 20px rgba(0,0,0,.06); }
    .dark .pr-barra { background:#1f2937; border-color:#374151; }
    .pr-solo-pc { display:none; }
    @media (min-width:1024px) { .pr-barra { display:none; } .pr-solo-pc { display:block; } }
    .pr-sel { width:100%; padding:.55rem 2rem .55rem .7rem; border:1.5px solid #d1d5db; border-radius:.6rem; font-size:.9rem; background-color:white; background-repeat:no-repeat; color:#111827; text-overflow:ellipsis; }
    .dark .pr-sel { background-color:#111827; color:#f9fafb; border-color:#4b5563; }
</style>

@php
    $gs = fn ($n) => 'Gs. ' . number_format((float) $n, 0, ',', '.');
    $total = $this->total();
@endphp

<div class="pr-grid"
     x-data
     x-on:presupuesto-buscar.window="$nextTick(() => $refs.buscar?.focus())">

    {{-- ─────────── Izquierda: cliente y productos ─────────── --}}
    <div style="display:flex;flex-direction:column;gap:1rem;min-width:0;">

        <section class="pr-card" aria-labelledby="pr-cli">
            <div class="pr-tit"><span id="pr-cli">Cliente</span>{{ $this->nuevoClienteAction }}</div>

            @if($clienteId)
                <div class="pr-chip-cli">
                    <svg style="width:1.3rem;height:1.3rem;color:#6d28d9;flex-shrink:0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M15.75 6a3.75 3.75 0 1 1-7.5 0 3.75 3.75 0 0 1 7.5 0ZM4.5 20.1a7.5 7.5 0 0 1 15 0"/></svg>
                    <div style="flex:1;min-width:0;">
                        <p style="font-weight:800;font-size:.95rem;color:#111827;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" class="dark:text-gray-100">{{ $clienteNombre }}</p>
                        <p style="font-size:.75rem;color:#6b7280;">Código {{ $clienteId }}{{ $clienteDetalle ? ' · ' . $clienteDetalle : '' }}</p>
                    </div>
                    <button type="button" wire:click="quitarCliente" class="pr-x" style="background:white;color:#6b7280;" aria-label="Cambiar de cliente">×</button>
                </div>
            @else
                <input type="search" class="pr-input" placeholder="Nombre, RUC o teléfono…" autocomplete="off"
                       wire:model.live.debounce.300ms="clienteBusqueda" aria-label="Buscar cliente">
                @if($clientesEncontrados)
                    <div class="pr-lista" role="listbox">
                        @foreach($clientesEncontrados as $c)
                            <button type="button" class="pr-op" wire:click="elegirCliente('{{ $c['custnr'] }}')" wire:key="cli-{{ $c['custnr'] }}">
                                <div style="flex:1;min-width:0;">
                                    <p style="font-weight:700;font-size:.9rem;">{{ $c['nombre'] }}</p>
                                    <p style="font-size:.72rem;color:#6b7280;">{{ $c['custnr'] }}{{ $c['detalle'] ? ' · ' . $c['detalle'] : '' }}</p>
                                </div>
                            </button>
                        @endforeach
                    </div>
                @elseif(mb_strlen(trim($clienteBusqueda)) >= 2)
                    <p style="font-size:.8rem;color:#6b7280;margin-top:.5rem;">No se encontró ningún cliente. Registralo con <strong>Nuevo</strong>.</p>
                @endif
            @endif

            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(9rem,1fr));gap:.6rem;margin-top:.8rem;">
                <label style="font-size:.72rem;font-weight:700;color:#6b7280;">Vendedor
                    <select class="pr-sel" wire:model="vendedorId" @disabled($vendedorBloqueado) style="margin-top:.2rem;">
                        <option value="">Sin vendedor</option>
                        @foreach($vendedores as $v)
                            <option value="{{ $v['id'] }}">{{ $v['nombre'] }}</option>
                        @endforeach
                    </select>
                </label>
                @if(count($depositos) > 1)
                    <label style="font-size:.72rem;font-weight:700;color:#6b7280;">Depósito
                        <select class="pr-sel" wire:model.live="depositoId" style="margin-top:.2rem;">
                            @foreach($depositos as $d)
                                <option value="{{ $d['id'] }}">{{ $d['nombre'] ?: $d['id'] }}</option>
                            @endforeach
                        </select>
                    </label>
                @endif
            </div>
        </section>

        <section class="pr-card" aria-labelledby="pr-prod">
            <div class="pr-tit"><span id="pr-prod">Agregar productos</span></div>
            <input type="search" x-ref="buscar" class="pr-input" placeholder="Nombre o código del producto…" autocomplete="off"
                   wire:model.live.debounce.300ms="search" aria-label="Buscar producto">
            @if($searchResults)
                <div class="pr-lista">
                    @foreach($searchResults as $r)
                        <button type="button" class="pr-op" wire:click="agregar('{{ $r['item'] }}')" wire:key="res-{{ $r['item'] }}">
                            <img src="{{ route('item-image.show', ['item' => $r['item']]) }}" alt="" loading="lazy" onerror="this.style.visibility='hidden'"
                                 style="width:2.6rem;height:2.6rem;border-radius:.45rem;object-fit:cover;background:#f3f4f6;flex-shrink:0;">
                            <div style="flex:1;min-width:0;">
                                <p style="font-weight:700;font-size:.88rem;line-height:1.25;">{{ $r['descr'] }}</p>
                                <p style="font-size:.72rem;color:#6b7280;">{{ $r['codigo'] }} · Stock {{ \App\Filament\Pages\PosPage::numero($r['stock']) }}{{ $r['metro'] ? ' m²' : '' }}</p>
                            </div>
                            <span style="font-weight:800;font-size:.85rem;color:#6d28d9;white-space:nowrap;">{{ $gs($r['precio']) }}{{ $r['metro'] ? '/m²' : '' }}</span>
                        </button>
                    @endforeach
                </div>
            @elseif(mb_strlen(trim($search)) >= 2)
                <p style="font-size:.8rem;color:#6b7280;margin-top:.5rem;">No hay productos con ese nombre o código.</p>
            @endif
        </section>
    </div>

    {{-- ─────────── Derecha: renglones y totales ─────────── --}}
    <div class="pr-lateral" style="display:flex;flex-direction:column;gap:1rem;min-width:0;">
        <section class="pr-card" aria-labelledby="pr-lin">
            <div class="pr-tit"><span id="pr-lin">Productos del presupuesto</span><span>{{ count($cart) }}</span></div>

            @forelse($cart as $i => $l)
                <div class="pr-linea" wire:key="lin-{{ $i }}-{{ $l['item'] }}">
                    <button type="button" wire:click="editarMedida({{ $i }})" style="flex:1;min-width:0;text-align:left;background:none;border:none;padding:0;cursor:pointer;" title="Cambiar cantidad y precio">
                        <p style="font-weight:700;font-size:.9rem;color:#111827;line-height:1.25;" class="dark:text-gray-100">{{ $l['descr'] }}</p>
                        <p style="font-size:.75rem;color:#6b7280;margin-top:.15rem;">
                            @if(isset($l['cajas']))
                                {{ $l['cajas'] }} caja(s) · {{ \App\Filament\Pages\PosPage::numero($l['qty']) }} m² × {{ $gs($l['precio']) }}/m²
                            @else
                                {{ \App\Filament\Pages\PosPage::numero($l['qty']) }} × {{ $gs($l['precio']) }}
                            @endif
                            <span style="color:#6d28d9;font-weight:700;">· cambiar</span>
                        </p>
                    </button>
                    <span style="font-weight:800;font-size:.9rem;white-space:nowrap;color:#111827;" class="dark:text-gray-100">{{ $gs($l['qty'] * $l['precio']) }}</span>
                    <button type="button" class="pr-x" wire:click="quitar({{ $i }})" wire:confirm="¿Quitar {{ $l['descr'] }} del presupuesto?" aria-label="Quitar {{ $l['descr'] }}">×</button>
                </div>
            @empty
                <p style="font-size:.85rem;color:#9ca3af;text-align:center;padding:1.5rem 0;">Todavía no agregaste productos.</p>
            @endforelse
        </section>

        <section class="pr-card">
            <div class="pr-fila"><span>Subtotal</span><strong>{{ $gs($this->subtotal()) }}</strong></div>
            <div class="pr-fila">
                <label for="pr-dscto">Descuento</label>
                <span style="display:flex;align-items:center;gap:.4rem;">
                    <input id="pr-dscto" type="number" inputmode="numeric" min="0" max="100" step="1" wire:model.live.debounce.400ms="pdscto"
                           class="pr-input" style="width:4.5rem;padding:.35rem .5rem;font-size:.9rem;text-align:right;">%
                    <span style="min-width:6rem;text-align:right;">− {{ $gs($this->descuento()) }}</span>
                </span>
            </div>
            <div class="pr-fila" style="border-top:1px solid #e5e7eb;margin-top:.4rem;padding-top:.6rem;font-size:1.1rem;">
                <span style="font-weight:800;">Total</span><strong style="font-size:1.25rem;color:#6d28d9;">{{ $gs($total) }}</strong>
            </div>
            <label for="pr-obs" style="display:block;font-size:.72rem;font-weight:700;color:#6b7280;margin-top:.8rem;">Observación (sale en el PDF)</label>
            <textarea id="pr-obs" wire:model="obs" rows="2" maxlength="200" class="pr-input" style="margin-top:.2rem;font-size:.9rem;" placeholder="Ej.: precio con instalación, entrega en 5 días"></textarea>

            <div class="pr-solo-pc" style="margin-top:1rem;">
                <button type="button" class="pr-guardar" wire:click="guardar" wire:loading.attr="disabled" wire:target="guardar" @disabled(!$cart || !$clienteId)>
                    {{ $editar ? 'Guardar cambios' : 'Guardar presupuesto' }} · {{ $gs($total) }}
                </button>
                @if(!$clienteId || !$cart)
                    <p style="font-size:.75rem;color:#6b7280;text-align:center;margin-top:.4rem;">Elegí el cliente y agregá al menos un producto.</p>
                @endif
            </div>
        </section>
    </div>
</div>

{{-- Celular: total y guardar siempre a mano --}}
<div class="pr-barra">
    <div style="flex:1;min-width:0;">
        <p style="font-size:.7rem;color:#6b7280;">{{ count($cart) }} producto(s){{ !$clienteId ? ' · falta el cliente' : '' }}</p>
        <p style="font-size:1.15rem;font-weight:900;color:#111827;" class="dark:text-gray-100">{{ $gs($total) }}</p>
    </div>
    <button type="button" class="pr-guardar" style="width:auto;padding:.8rem 1.2rem;" wire:click="guardar" wire:loading.attr="disabled" wire:target="guardar" @disabled(!$cart || !$clienteId)>
        Guardar
    </button>
</div>

@include('filament.pages.partials.pos-medida')
</x-filament-panels::page>
