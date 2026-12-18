@php
    $decPrecio = \App\Filament\Resources\ItemResource::decimalesPrecio();
    $decCant = max(0, min(4, (int) (auth()->user()?->empresa?->decimales_cantidad ?? 0)));
@endphp
<div x-data="{ tab: 'info' }" class="w-full">
    <!-- Pestañas -->
    <div class="flex space-x-1 border-b border-gray-300 mb-3">
        <button
            @click.stop="tab = 'info'"
            type="button"
            :class="tab === 'info' ? 'border-b-2 border-blue-600 text-blue-600' : 'text-gray-500'"
            class="px-3 py-2 font-medium text-xs transition-colors"
        >
            Información
        </button>
        <button
            @click.stop="tab = 'foto'"
            type="button"
            :class="tab === 'foto' ? 'border-b-2 border-blue-600 text-blue-600' : 'text-gray-500'"
            class="px-3 py-2 font-medium text-xs transition-colors"
        >
            Foto
        </button>
    </div>

    <!-- Contenido: Información -->
    <div x-show="tab === 'info'" class="space-y-2">
        @php
            // Datos que viven en otras tablas de Delphi (nombre de la categoría, proveedor y marca).
            $nombre = function (string $tabla, string $clave, string $campo, $valor) {
                $valor = trim((string) $valor);
                if ($valor === '') return null;
                try {
                    $n = \Illuminate\Support\Facades\DB::connection('delphi')->table($tabla)->where($clave, $valor)->value($campo);
                } catch (\Throwable $e) {
                    return null;
                }
                return $n !== null && trim((string) $n) !== '' ? trim((string) $n) : null;
            };
            $categoria = $nombre('grupo', 'grupnr', 'descr', $record->grupnr);
            $proveedor = $nombre('proveedor', 'suppnr', 'suppname', $record->suppnr);
            $marca     = $nombre('marca', 'marnr', 'descr', $record->marnr);
            $iva       = match ((int) $record->iva) { 10 => '10 %', 5 => '5 %', 0 => 'Exenta', default => $record->iva . ' %' };
            $esMetro   = \App\Filament\Pages\PosPage::esMetro($record->unit);
            $fecha     = fn ($f) => $f ? \Carbon\Carbon::parse($f)->format('d/m/Y') : null;
            $cant      = fn ($n) => rtrim(rtrim(number_format((float) $n, 4, ',', '.'), '0'), ',');
            $datos = array_filter([
                'Categoría'      => $categoria ?? (trim((string) $record->grupnr) !== '' ? 'Código ' . trim($record->grupnr) : null),
                'Proveedor'      => $proveedor ?? (trim((string) $record->suppnr) !== '' ? 'Código ' . trim($record->suppnr) : null),
                'Marca'          => $marca,
                'Unidad'         => trim((string) $record->unit) ?: null,
                'Metros por caja'=> $esMetro && (float) $record->pack > 0 ? $cant($record->pack) . ' m²' : null,
                'IVA'            => $iva,
                'Stock mínimo'   => (float) $record->stk_minimo > 0 ? $cant($record->stk_minimo) : null,
                'Ubicación'      => trim((string) $record->ubicacion) ?: null,
                'Última compra'  => $fecha($record->fecha_compra) ? $fecha($record->fecha_compra) . ((float) $record->ult_compra > 0 ? ' · ' . $cant($record->ult_compra) . ' unid.' : '') : null,
                'Última venta'   => $fecha($record->fecha_venta),
            ], fn ($v) => $v !== null && $v !== '');
        @endphp
        <style>
            .ivm-grid { display: grid; gap: .5rem; grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .ivm-grid.tres { grid-template-columns: repeat(3, minmax(0, 1fr)); }
            .ivm-box { border: 1px solid #e5e7eb; border-radius: .6rem; padding: .5rem .65rem; background: #f9fafb; min-width: 0; }
            .ivm-box p { margin: 0; }
            .ivm-lbl { font-size: .66rem; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; color: #6b7280; }
            .ivm-val { font-size: .85rem; font-weight: 700; color: #111827; margin-top: .15rem !important; overflow-wrap: anywhere; }
            .ivm-precio { text-align: center; }
            .ivm-precio .ivm-val { font-size: .95rem; }
            .ivm-p1 { background: #eff6ff; border-color: #bfdbfe; } .ivm-p1 .ivm-val { color: #1d4ed8; }
            .ivm-p2 { background: #faf5ff; border-color: #e9d5ff; } .ivm-p2 .ivm-val { color: #7e22ce; }
            .ivm-p3 { background: #f0fdf4; border-color: #bbf7d0; } .ivm-p3 .ivm-val { color: #15803d; }
            .ivm-tit { font-size: .7rem; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; color: #6b7280; margin: .35rem 0 .3rem; }
            .dark .ivm-box { background: rgba(255,255,255,.04); border-color: rgba(255,255,255,.1); }
            .dark .ivm-val { color: #f9fafb; }
            .dark .ivm-p1 .ivm-val { color: #93c5fd; } .dark .ivm-p2 .ivm-val { color: #d8b4fe; } .dark .ivm-p3 .ivm-val { color: #86efac; }
            @media (max-width: 480px) { .ivm-grid.tres { grid-template-columns: minmax(0, 1fr); } }
        </style>

        <!-- Códigos -->
        <div class="ivm-grid">
            <div class="ivm-box"><p class="ivm-lbl">Referencia</p><p class="ivm-val">{{ trim((string) $record->scode) ?: '—' }}</p></div>
            <div class="ivm-box"><p class="ivm-lbl">Código de barra</p><p class="ivm-val">{{ trim((string) $record->scode1) ?: '—' }}</p></div>
        </div>

        <!-- Datos generales: categoría, proveedor, marca, unidad, IVA... (solo los que tiene cargados) -->
        <p class="ivm-tit">Datos del producto</p>
        <div class="ivm-grid">
            @foreach($datos as $etiqueta => $valor)
                <div class="ivm-box"><p class="ivm-lbl">{{ $etiqueta }}</p><p class="ivm-val">{{ $valor }}</p></div>
            @endforeach
        </div>

        <!-- Precios -->
        <p class="ivm-tit">Precios</p>
        <div class="ivm-grid tres">
            @foreach([1, 2, 3] as $n)
                <div class="ivm-box ivm-precio ivm-p{{ $n }}"><p class="ivm-lbl">Precio {{ $n }}</p><p class="ivm-val">Gs. {{ number_format((float) $record->{'precio' . $n}, $decPrecio, ',', '.') }}</p></div>
            @endforeach
        </div>

        <!-- Stock por Depósito -->
        @php
            try {
                $nombresDepo = \Illuminate\Support\Facades\DB::connection('delphi')
                    ->table('deposito')
                    ->get(['deponr', 'depo_nombre'])
                    ->mapWithKeys(fn ($d) => [trim((string) $d->deponr) => trim((string) $d->depo_nombre)])
                    ->filter()
                    ->all();
            } catch (\Throwable $e) {
                $nombresDepo = [];
            }
        @endphp
        <div>
            <p class="text-xs font-semibold text-gray-600 dark:text-gray-400 uppercase tracking-wide mb-1">Stock por Depósito</p>
            <div class="overflow-x-auto border border-gray-200 dark:border-gray-700 rounded text-sm">
                <table class="w-full text-xs">
                    <thead class="bg-gray-50 dark:bg-gray-800 border-b border-gray-200 dark:border-gray-700">
                        <tr>
                            <th class="text-left py-1 px-2 font-semibold text-gray-700 dark:text-gray-300">Código</th>
                            <th class="text-left py-1 px-2 font-semibold text-gray-700 dark:text-gray-300">Depósito</th>
                            <th class="text-right py-1 px-2 font-semibold text-gray-700 dark:text-gray-300">Cantidad</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                        @forelse($record->depos as $depo)
                            <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/50">
                                <td class="py-1 px-2 text-gray-600 dark:text-gray-400">{{ $depo->depo }}</td>
                                <td class="py-1 px-2 font-medium text-gray-900 dark:text-white">{{ $nombresDepo[trim((string) $depo->depo)] ?? strtoupper($depo->depo) }}</td>
                                <td class="py-1 px-2 text-right font-bold text-orange-600 dark:text-orange-400">{{ number_format($depo->xqty, $decCant, ',', '.') }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="py-1 px-2 text-center text-gray-500 dark:text-gray-400">Sin depósitos</td>
                            </tr>
                        @endforelse
                        <tr class="bg-gray-100 dark:bg-gray-800 font-semibold border-t-2 border-gray-300 dark:border-gray-600">
                            <td class="py-1 px-2 text-gray-900 dark:text-white">TOTAL</td>
                            <td class="py-1 px-2"></td>
                            <td class="py-1 px-2 text-right text-gray-900 dark:text-white">{{ number_format($record->depos->sum('xqty'), $decCant, ',', '.') }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- Contenido: Foto -->
    <div x-show="tab === 'foto'" class="w-full py-4" style="display: flex; justify-content: center; align-items: flex-start; overflow: auto;">
        @php
            $nros = [];
            try {
                $nros = app(\App\Services\Productos\FotosProducto::class)->listar($record->item);
            } catch (\Exception $e) {
                $nros = [];
            }
        @endphp

        @if(!empty($nros))
            <div class="text-center w-full px-2" x-data="{ i: 0 }" style="width: 100%;">
                <div style="display: flex; justify-content: center;">
                    @foreach($nros as $k => $nro)
                        <img
                            x-show="i === {{ $k }}"
                            @if($k > 0) x-cloak @endif
                            src="{{ route('item-image.show', ['item' => $record->item, 'nro' => $nro]) }}"
                            alt="Foto {{ $k + 1 }} de {{ $record->descr }}"
                            loading="lazy"
                            class="rounded-lg shadow-lg"
                            style="max-width: 100%; max-height: 500px; object-fit: contain; display: block;"
                        />
                    @endforeach
                </div>
                @if(count($nros) > 1)
                    <div style="display: flex; gap: .5rem; justify-content: center; flex-wrap: wrap; margin-top: .75rem;">
                        @foreach($nros as $k => $nro)
                            <button type="button" @click.stop="i = {{ $k }}" :style="i === {{ $k }} ? 'border-color:#0047AB' : 'border-color:transparent'" style="width: 3.4rem; height: 3.4rem; border: 2px solid transparent; border-radius: .5rem; overflow: hidden; padding: 0; cursor: pointer;" aria-label="Ver foto {{ $k + 1 }}">
                                <img src="{{ route('item-image.show', ['item' => $record->item, 'nro' => $nro]) }}" alt="" loading="lazy" style="width: 100%; height: 100%; object-fit: cover; display: block;">
                            </button>
                        @endforeach
                    </div>
                @endif
            </div>
        @else
            <div class="text-center space-y-3 w-full">
                <svg class="w-16 h-16 mx-auto text-gray-300" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"></path>
                </svg>
                <p class="text-gray-500 text-sm">Sin foto disponible</p>
            </div>
        @endif
    </div>
</div>
