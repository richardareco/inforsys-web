@extends('tienda.layout', ['tituloPagina' => 'Pedido ' . $pedido->codigo, 'descripcionPagina' => 'Pedido ' . $pedido->codigo])

@php
    $base = '/tienda/' . $t->slug;
    $gs = fn ($v) => 'Gs. ' . number_format((float) $v, 0, ',', '.');
    $cant = fn ($v) => rtrim(rtrim(number_format((float) $v, 3, ',', '.'), '0'), ',');
    $conPrecios = (bool) $t->mostrar_precios;
    $estado = match ($pedido->estado) {
        'vendido' => ['ok', 'Pedido confirmado', 'Tu pedido fue confirmado por la tienda. ¡Gracias por tu compra!'],
        'anulado' => ['no', 'Pedido anulado', 'La tienda no pudo confirmar este pedido' . ($pedido->motivo_anulacion ? ': ' . $pedido->motivo_anulacion : '.') ],
        default   => ['pend', '¡Recibimos tu pedido!', 'Te vamos a contactar al ' . $pedido->telefonoLegible() . ' para confirmarlo y coordinar el pago y la entrega.'],
    };
    $avisoWa = $t->enlaceWhatsapp('Hola, hice el pedido ' . $pedido->codigo . ' en la tienda web.');
@endphp

@section('estilos')
    .ped { max-width: 40rem; margin: 2rem auto 3rem; }
    .ped-card { background: #fff; border: 1px solid var(--bd); border-radius: 1.2rem; padding: 1.5rem; box-shadow: 0 10px 30px -20px rgba(0,0,0,.25); }
    .ped-top { text-align: center; padding-bottom: 1.2rem; border-bottom: 1px dashed var(--bd); margin-bottom: 1.1rem; }
    .ped-ico { width: 3.6rem; height: 3.6rem; border-radius: 999px; display: grid; place-items: center; margin: 0 auto .8rem; font-size: 1.7rem; }
    .ped-ico.pend, .ped-ico.ok { background: #ecfdf5; color: #059669; }
    .ped-ico.no { background: #fef2f2; color: #dc2626; }
    .ped-top h1 { font-size: 1.45rem; letter-spacing: -.02em; margin: 0 0 .35rem; }
    .ped-top p { color: var(--mu); margin: 0; line-height: 1.45; }
    .ped-cod { display: inline-block; margin-top: .9rem; padding: .35rem .9rem; border-radius: 999px; background: #f3f4f6; font-weight: 800; letter-spacing: .04em; }
    .ped-lin { display: flex; justify-content: space-between; gap: 1rem; padding: .55rem 0; border-bottom: 1px solid #f3f4f6; font-size: .92rem; }
    .ped-lin .n { font-weight: 600; } .ped-lin .q { color: var(--mu); font-size: .82rem; }
    .ped-lin .s { white-space: nowrap; font-weight: 700; }
    .ped-tot { display: flex; justify-content: space-between; font-size: 1.15rem; font-weight: 800; padding-top: .8rem; }
    .ped-nota { font-size: .78rem; color: var(--mu); margin-top: .3rem; }
    .ped-datos { display: grid; grid-template-columns: auto 1fr; gap: .35rem 1rem; font-size: .88rem; margin-top: 1.2rem; padding-top: 1rem; border-top: 1px dashed var(--bd); }
    .ped-datos dt { color: var(--mu); } .ped-datos dd { margin: 0; font-weight: 600; }
    .ped-acc { display: flex; flex-wrap: wrap; gap: .6rem; justify-content: center; margin-top: 1.4rem; }
    .ped-h2 { font-size: .8rem; text-transform: uppercase; letter-spacing: .06em; color: var(--mu); margin: 0 0 .3rem; }
@endsection

@section('contenido')
<main class="wrap">
    <div class="ped">
        <div class="ped-card">
            <div class="ped-top">
                <div class="ped-ico {{ $estado[0] }}">{{ $estado[0] === 'no' ? '✕' : '✓' }}</div>
                <h1>{{ $estado[1] }}</h1>
                <p>{{ $estado[2] }}</p>
                <span class="ped-cod">{{ $pedido->codigo }}</span>
            </div>

            <h2 class="ped-h2">Tu pedido</h2>
            @foreach($pedido->items as $it)
                <div class="ped-lin">
                    <div><div class="n">{{ $it->descr }}</div><div class="q">{{ $cant($it->cantidad) }} x @if($conPrecios){{ $gs($it->precio) }}@else unidad(es)@endif</div></div>
                    @if($conPrecios)<div class="s">{{ $gs($it->subtotal) }}</div>@endif
                </div>
            @endforeach
            @if($conPrecios)
                <div class="ped-tot"><span>Total</span><span>{{ $gs($pedido->total) }}</span></div>
                <div class="ped-nota">{{ $pedido->entrega_tipo === 'envio' ? 'El costo del envío, si corresponde, te lo confirma el vendedor.' : 'El total final te lo confirma el vendedor.' }}</div>
            @endif

            <dl class="ped-datos">
                <dt>Nombre</dt><dd>{{ $pedido->nombre_cliente }}</dd>
                <dt>Teléfono</dt><dd>{{ $pedido->telefonoLegible() }}</dd>
                <dt>Entrega</dt><dd>{{ $pedido->entrega_tipo === 'envio' ? 'Envío a ' . $pedido->direccion_entrega : 'Retiro en el local' . ($t->direccion ? ' (' . $t->direccion . ')' : '') }}</dd>
                <dt>Pago</dt><dd>{{ \App\Services\Tienda\PedidosTienda::FORMAS_PAGO_CLIENTE[$pedido->forma_pago] ?? ucfirst($pedido->forma_pago) }}</dd>
                @if($pedido->ruc)<dt>RUC / CI</dt><dd>{{ $pedido->ruc }}</dd>@endif
                @if($pedido->observacion)<dt>Aclaración</dt><dd>{{ $pedido->observacion }}</dd>@endif
                <dt>Fecha</dt><dd>{{ $pedido->created_at->format('d/m/Y H:i') }}</dd>
            </dl>

            <div class="ped-acc">
                @if($avisoWa && $pedido->estado === 'pendiente')
                    <a class="btn wa" href="{{ $avisoWa }}" target="_blank" rel="noopener">Avisar por WhatsApp</a>
                @endif
                <a class="btn sec" href="{{ $base }}">Seguir comprando</a>
            </div>
        </div>
        <p class="ped-nota" style="text-align:center;margin-top:1rem">Guardá este enlace para ver el estado de tu pedido.</p>
    </div>
</main>
@endsection
