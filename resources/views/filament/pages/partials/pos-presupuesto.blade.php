{{-- Venta cargada desde un presupuesto ("Pasar a ventas"): al cobrar el presupuesto queda como vendido. --}}
@if($presupuestoNr)
    <div role="status" style="display:flex;align-items:center;gap:.5rem;padding:.45rem .65rem;background:#f5f3ff;border-top:1px solid #ddd6fe;font-size:.75rem;color:#5b21b6;flex-shrink:0;{{ $estilo ?? '' }}">
        <svg style="width:1rem;height:1rem;flex-shrink:0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6M7 3h10a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Z"/></svg>
        <span style="flex:1;min-width:0;"><strong>Presupuesto {{ $presupuestoNr }}</strong> · al cobrar queda como vendido</span>
        <button type="button" wire:click="quitarPresupuesto" title="Vender sin marcar el presupuesto"
                style="border:none;background:none;color:#7c3aed;font-weight:800;cursor:pointer;font-size:.72rem;">Desvincular</button>
    </div>
@endif
