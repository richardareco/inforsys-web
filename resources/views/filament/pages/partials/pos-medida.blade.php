{{--
    Ventana de cantidad y precio (Configuraciones → Ventas → "Pedir cantidad y precio"). Compartida por los tres POS.
    Productos con unidad Metro: se cargan los metros y se vende por caja cerrada (items.pack = metros por caja);
    la venta se guarda en metros (cajas × pack) con el precio por metro. El servidor vuelve a validar todo.
--}}
@if($medida)
@php $m = $medida; @endphp
<style>
    .pm-fondo { position:fixed; inset:0; z-index:10050; background:rgba(17,24,39,.45); display:flex; align-items:center; justify-content:center; padding:1rem; }
    .pm-caja { background:white; width:100%; max-width:430px; border-radius:1rem; box-shadow:0 20px 50px rgba(0,0,0,.25); padding:1.1rem 1.1rem 1rem; max-height:calc(100vh - 2rem); overflow-y:auto; }
    .pm-tira { display:none; width:2.5rem; height:.25rem; border-radius:9px; background:#d1d5db; margin:0 auto .7rem; }
    .pm-label { display:block; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; font-size:.72rem; font-weight:700; color:#374151; margin-bottom:.25rem; }
    .pm-input { width:100%; padding:.6rem .7rem; border:1.5px solid #d1d5db; border-radius:.6rem; font-size:1.05rem; font-weight:700; outline:none; background:white; color:#111827; }
    .pm-input:focus { border-color:#6d28d9; box-shadow:0 0 0 3px rgba(109,40,217,.12); }
    .pm-paso { display:flex; align-items:stretch; border:1.5px solid #d1d5db; border-radius:.6rem; overflow:hidden; }
    .pm-paso button { width:2.6rem; border:none; background:#f3f4f6; font-size:1.2rem; font-weight:800; color:#4b5563; cursor:pointer; }
    .pm-paso input { flex:1; min-width:0; border:none; text-align:center; font-size:1.05rem; font-weight:800; outline:none; padding:.55rem 0; }
    .pm-ayuda { font-size:.66rem; color:#6b7280; margin-top:.2rem; }
    .pm-chip { padding:.35rem .6rem; border:1.5px solid #e5e7eb; border-radius:.5rem; background:white; font-size:.7rem; font-weight:800; color:#374151; cursor:pointer; white-space:nowrap; }
    .pm-chip.activo { border-color:#6d28d9; background:#f5f3ff; color:#6d28d9; }
    .pm-boton { width:100%; padding:.8rem; border:none; border-radius:.7rem; background:#6d28d9; color:white; font-size:.95rem; font-weight:800; cursor:pointer; }
    .pm-boton:disabled { opacity:.5; cursor:not-allowed; }
    .dark .pm-caja { background:#1f2937; }
    .dark .pm-input, .dark .pm-paso input { background:#111827; color:#f9fafb; border-color:#4b5563; }
    @media (max-width: 640px) {
        .pm-fondo { align-items:flex-end; padding:0; }
        .pm-caja { max-width:none; border-radius:1.1rem 1.1rem 0 0; padding-bottom:calc(1rem + env(safe-area-inset-bottom)); max-height:88vh; }
        .pm-tira { display:block; }
    }
</style>

<div class="pm-fondo" wire:key="medida-{{ $m['item'] }}-{{ $m['index'] ?? 'nuevo' }}"
     x-data="{
        metro: @js($m['metro']), pack: @js($m['pack']), stock: @js($m['stock']), sinStock: @js($m['sinStock']),
        minimo: @js($m['minimo']),
        metros: '', cajas: 1, cantidad: 1, desperdicio: false, precio: @js($m['precio']),
        enviando: false,
        init() {
            const c = @js($m['cantidad']);
            if (this.metro) {
                this.cajas = c ? c : 1;
                this.metros = c ? this.fmt(c * this.pack) : '';
            } else {
                this.cantidad = c ? c : 1;
            }
            this.$nextTick(() => { const f = this.$refs.primero; if (f) { f.focus(); f.select && f.select(); } });
        },
        num(v) { return parseFloat(String(v ?? '').replace(/\s/g, '').replace(',', '.')) || 0; },
        fmt(n, d = 2) { return Number(n || 0).toLocaleString('es-PY', { maximumFractionDigits: d }); },
        get equivalente() { return this.num(this.metros) * (this.desperdicio ? 1.1 : 1) / this.pack; },
        recalcular() { const e = this.equivalente; this.cajas = e > 0 ? Math.max(1, Math.ceil(e - 1e-9)) : 1; },
        get metrosFinales() { return Math.round(this.cajas * this.pack * 10000) / 10000; },
        get cant() { return this.metro ? this.metrosFinales : (parseInt(this.cantidad) || 0); },
        get subtotal() { return Math.round(this.cant * this.num(this.precio)); },
        get maxCajas() { return Math.max(0, Math.floor(Math.round(this.stock / this.pack * 1e6) / 1e6)); },
        get faltaStock() { return !this.sinStock && this.cant > this.stock + 0.0001; },
        get precioBajo() { return this.num(this.precio) < this.minimo; },
        get valido() { return this.cant > 0 && this.num(this.precio) > 0 && !this.precioBajo && !this.faltaStock; },
        mas() { if (this.metro) { this.cajas = (parseInt(this.cajas) || 0) + 1; } else { this.cantidad = (parseInt(this.cantidad) || 0) + 1; } },
        menos() { if (this.metro) { this.cajas = Math.max(1, (parseInt(this.cajas) || 1) - 1); } else { this.cantidad = Math.max(1, (parseInt(this.cantidad) || 1) - 1); } },
        confirmar() {
            if (!this.valido || this.enviando) return;
            this.enviando = true;
            $wire.confirmarMedida(this.metro ? parseInt(this.cajas) : parseInt(this.cantidad), this.num(this.precio)).finally(() => this.enviando = false);
        }
     }"
     @keydown.escape.window.prevent="$wire.cerrarMedida()"
     @click.self="$wire.cerrarMedida()">
    <div class="pm-caja" role="dialog" aria-modal="true" aria-labelledby="pm-titulo" @keydown.enter.prevent="confirmar()">
        <div class="pm-tira"></div>

        {{-- Producto --}}
        <div style="display:flex;gap:.7rem;align-items:center;margin-bottom:.9rem;">
            <img src="{{ route('item-image.show', ['item' => $m['item']]) }}" alt="" onerror="this.style.display='none'"
                 style="width:3.2rem;height:3.2rem;border-radius:.5rem;object-fit:cover;background:#f3f4f6;flex-shrink:0;">
            <div style="flex:1;min-width:0;">
                <p id="pm-titulo" style="font-size:.95rem;font-weight:800;color:#111827;line-height:1.2;" class="dark:text-gray-100">{{ $m['descr'] }}</p>
                <p style="font-size:.72rem;color:#6b7280;margin-top:.15rem;">
                    @if($m['metro'])
                        Stock: {{ \App\Filament\Pages\PosPage::numero($m['stock']) }} m² ({{ max(0, (int) floor(round($m['stock'] / $m['pack'], 6))) }} cajas) · {{ \App\Filament\Pages\PosPage::numero($m['pack']) }} m² por caja
                    @else
                        Stock: {{ \App\Filament\Pages\PosPage::numero($m['stock']) }}
                    @endif
                </p>
            </div>
            <button type="button" wire:click="cerrarMedida" aria-label="Cerrar"
                    style="border:none;background:#f3f4f6;border-radius:.5rem;width:2rem;height:2rem;font-size:1.1rem;color:#6b7280;cursor:pointer;flex-shrink:0;">×</button>
        </div>

        @if($m['metro'])
            {{-- Metros → cajas cerradas --}}
            <div style="display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:.6rem;align-items:start;">
                <div>
                    <label class="pm-label" for="pm-metros">Metros cuadrados (m²)</label>
                    <input id="pm-metros" x-ref="primero" class="pm-input" type="text" inputmode="decimal" placeholder="0,00"
                           x-model="metros" @input="recalcular()" autocomplete="off">
                    <p class="pm-ayuda" x-show="num(metros) > 0">Equivale a <span x-text="fmt(equivalente, 1)"></span> cajas</p>
                </div>
                <div>
                    <label class="pm-label" for="pm-cajas">Cajas a llevar</label>
                    <div class="pm-paso">
                        <button type="button" @click="menos()" aria-label="Una caja menos">−</button>
                        <input id="pm-cajas" type="number" inputmode="numeric" min="1" step="1" x-model.number="cajas">
                        <button type="button" @click="mas()" aria-label="Una caja más">+</button>
                    </div>
                    <p class="pm-ayuda">Cajas cerradas: <strong x-text="fmt(metrosFinales) + ' m²'"></strong></p>
                </div>
            </div>
            <label style="display:flex;align-items:center;gap:.45rem;margin-top:.7rem;font-size:.78rem;color:#374151;cursor:pointer;">
                <input type="checkbox" x-model="desperdicio" @change="recalcular()" style="width:1rem;height:1rem;accent-color:#6d28d9;">
                +10% para desperdicio / cortes
            </label>
        @else
            <div>
                <label class="pm-label" for="pm-cant">Cantidad</label>
                <div class="pm-paso" style="max-width:14rem;">
                    <button type="button" @click="menos()" aria-label="Uno menos">−</button>
                    <input id="pm-cant" x-ref="primero" type="number" inputmode="numeric" min="1" step="1" x-model.number="cantidad">
                    <button type="button" @click="mas()" aria-label="Uno más">+</button>
                </div>
            </div>
        @endif

        {{-- Precio --}}
        <div style="margin-top:.85rem;">
            <label class="pm-label" for="pm-precio">{{ $m['metro'] ? 'Precio por m²' : 'Precio unitario' }}</label>
            <div style="display:flex;gap:.4rem;align-items:center;flex-wrap:wrap;">
                <input id="pm-precio" class="pm-input" type="number" inputmode="numeric" min="0" step="any" x-model="precio" style="flex:1;min-width:8rem;">
                @foreach($m['precios'] as $nombre => $valor)
                    <button type="button" class="pm-chip" :class="num(precio) === {{ $valor }} && 'activo'" @click="precio = {{ $valor }}"
                            title="Gs. {{ number_format($valor, 0, ',', '.') }}">{{ $nombre }}</button>
                @endforeach
            </div>
            <p class="pm-ayuda" x-show="precioBajo" style="color:#dc2626;font-weight:700;">Mínimo para este usuario: Gs. {{ number_format($m['minimo'], 0, ',', '.') }}</p>
        </div>

        <p x-show="faltaStock" style="margin-top:.6rem;font-size:.75rem;font-weight:700;color:#dc2626;">
            @if($m['metro'])
                <span x-text="maxCajas > 0 ? 'No hay stock suficiente: alcanza para ' + maxCajas + ' caja(s).' : 'Sin stock disponible.'"></span>
            @else
                No hay stock suficiente.
            @endif
        </p>

        <div style="display:flex;justify-content:space-between;align-items:baseline;margin:.9rem 0 .6rem;">
            <span style="font-size:.8rem;color:#6b7280;">Subtotal</span>
            <span style="font-size:1.15rem;font-weight:900;color:#111827;" class="dark:text-gray-100" x-text="'Gs. ' + fmt(subtotal, 0)"></span>
        </div>
        <button type="button" class="pm-boton" :disabled="!valido || enviando" @click="confirmar()">
            {{ $m['index'] !== null ? 'Guardar cambios' : ($m['accion'] ?? 'Agregar a la venta') }} · <span x-text="'Gs. ' + fmt(subtotal, 0)"></span>
        </button>
    </div>
</div>
@endif
