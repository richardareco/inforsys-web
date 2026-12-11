{{-- Ticket o factura electrónica (solo si la empresa configuró la facturación). Compartido por los tres tipos de POS. --}}
@if($this->facturaHabilitada())
    @php $sinRuc = $comprobante === 'factura' && !$this->rucClienteActual(); @endphp
    <div class="pos-comprobante" style="display:flex;align-items:center;gap:.4rem;flex-wrap:wrap;{{ $estilo ?? '' }}">
        <span style="font-size:.65rem;font-weight:700;color:#6b7280;text-transform:uppercase;letter-spacing:.04em;">Comprobante</span>
        <div role="radiogroup" aria-label="Comprobante" style="display:inline-flex;border:1.5px solid #d1d5db;border-radius:.5rem;overflow:hidden;">
            @foreach(['ticket' => 'Ticket', 'factura' => 'Factura'] as $valor => $texto)
                <button type="button" role="radio" aria-checked="{{ $comprobante === $valor ? 'true' : 'false' }}"
                        wire:click="elegirComprobante('{{ $valor }}')"
                        style="padding:.3rem .75rem;font-size:.75rem;font-weight:800;border:none;cursor:pointer;
                               background:{{ $comprobante === $valor ? ($valor === 'factura' ? '#0047AB' : '#374151') : 'white' }};
                               color:{{ $comprobante === $valor ? 'white' : '#4b5563' }};">
                    {{ $texto }}
                </button>
            @endforeach
        </div>
        @if($sinRuc)
            <span style="font-size:.68rem;font-weight:700;color:#dc2626;">El cliente no tiene RUC válido</span>
        @endif
    </div>
@endif
