{{-- Campo RUC del alta rápida de cliente del POS, con la consulta a la SET (si la empresa la activó). --}}
<div>
    <label style="font-size:.65rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:#6b7280;display:block;margin-bottom:.25rem;">RUC</label>
    <div style="display:flex;gap:.35rem;">
        <input wire:model="newClienteRuc" type="text" placeholder="80012345-6"
               wire:keydown.enter.prevent="consultarRucCliente"
               style="flex:1;min-width:0;padding:.5rem;border:1.5px solid #d1d5db;border-radius:.5rem;font-size:.8rem;outline:none;"/>
        @if(\App\Services\Terceros\ConsultaRuc::habilitada())
            <button type="button" wire:click="consultarRucCliente" wire:loading.attr="disabled" wire:target="consultarRucCliente"
                    title="Consultar en la SET" aria-label="Consultar el RUC en la SET"
                    style="padding:0 .7rem;border:none;border-radius:.5rem;background:#0047AB;color:white;font-size:.72rem;font-weight:800;cursor:pointer;display:flex;align-items:center;gap:.3rem;">
                <svg style="width:.9rem;height:.9rem" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="m21 21-4.35-4.35M17 10.5a6.5 6.5 0 1 1-13 0 6.5 6.5 0 0 1 13 0Z"/></svg>
                <span wire:loading.remove wire:target="consultarRucCliente">SET</span>
                <span wire:loading wire:target="consultarRucCliente">…</span>
            </button>
        @endif
    </div>
    <p style="font-size:.62rem;color:#9ca3af;margin-top:.2rem;">Con guion y dígito verificador. Sin guion se toma como cédula.</p>
</div>
