<?php

namespace App\Services\WhatsApp;

use App\Models\Empresa;
use App\Models\User;
use App\Models\WaAgenteConfig;
use App\Models\WaPedido;
use App\Services\Ventas\VentaDelphi;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pasa un pedido de WhatsApp a venta en la base Delphi cuando el vendedor lo marca como pagado.
 * Replica lo que hace el POS (invo1 flag 4, invo2, descuento de stock en items e itemsdepo y, si el
 * módulo de caja está activo, el cobro en cajareg), todo en una sola transacción.
 */
class VentaDelphiService
{
    public function __construct(private Empresa $empresa) {}

    /** @return string número de comprobante (invnr) generado */
    public function pagar(WaPedido $pedido, ?User $user): string
    {
        // Se "reclama" el pedido de forma atómica para que dos clics no generen dos ventas
        $reclamado = WaPedido::whereKey($pedido->id)->where('estado', 'pendiente')->update(['estado' => 'procesando']);
        if (!$reclamado) {
            throw new ReglaDeNegocio('Este pedido ya fue procesado o no está pendiente.');
        }

        try {
            [$invnr, $custnr] = $this->registrarVenta($pedido->fresh('items'), $user);
        } catch (Throwable $e) {
            WaPedido::whereKey($pedido->id)->update(['estado' => 'pendiente']);
            throw $e;
        }

        try {
            WaPedido::whereKey($pedido->id)->update([
                'estado' => 'pagado', 'venta_invnr' => $invnr, 'cliente_delphi' => $custnr,
                'pagado_at' => now(), 'gestionado_por' => $user?->id, 'gestionado_at' => now(),
            ]);
        } catch (Throwable $e) {
            // La venta ya está en el sistema: dejar rastro para corregirlo a mano
            Log::critical("WhatsApp: venta {$invnr} creada para el pedido {$pedido->id} pero no se pudo marcar como pagado: " . $e->getMessage());
            throw $e;
        }

        return $invnr;
    }

    public function anular(WaPedido $pedido, ?User $user, string $motivo): void
    {
        $ok = WaPedido::whereKey($pedido->id)->whereIn('estado', ['pendiente', 'borrador'])->update([
            'estado' => 'anulado', 'nota_interna' => $motivo, 'anulado_at' => now(),
            'gestionado_por' => $user?->id, 'gestionado_at' => now(),
        ]);

        if (!$ok) {
            throw new ReglaDeNegocio('Solo se pueden anular pedidos pendientes o sin confirmar.');
        }
    }

    /** @return array{0: string, 1: string} [invnr, custnr] */
    private function registrarVenta(WaPedido $pedido, ?User $user): array
    {
        $venta  = new VentaDelphi($this->empresa);
        $config = WaAgenteConfig::where('empresa_id', $this->empresa->id)->first();

        $items = $pedido->items->map(fn ($it) => [
            'item' => $it->item, 'descr' => $it->descr, 'cantidad' => (float) $it->cantidad, 'precio' => (float) $it->precio,
        ])->all();

        // Mismos depósitos que usa el catálogo del agente para mostrar stock (sin configurar = todos, en orden).
        // Con el módulo de caja el pedido pagado se cobra con la forma de pago que eligió el cliente.
        $r = $venta->registrar(
            $items,
            (float) $pedido->total,
            ['nombre' => $pedido->nombre_cliente, 'telefono' => $pedido->telefono, 'direccion' => $pedido->direccion_entrega, 'ruc' => $pedido->ruc],
            $user,
            (array) ($config?->depositos ?? []),
            (string) $pedido->forma_pago,
            'Cliente WhatsApp',
        );

        return [$r['invnr'], $r['custnr']];
    }
}
