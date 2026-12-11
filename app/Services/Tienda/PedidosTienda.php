<?php

namespace App\Services\Tienda;

use App\Models\EcomConfig;
use App\Models\Empresa;
use App\Models\TiendaPedido;
use App\Models\User;
use App\Services\Ventas\VentaDelphi;
use App\Services\WhatsApp\ReglaDeNegocio;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Pedidos de la tienda online (modo "Generar pedido en el sistema").
 *
 * - El cliente arma el carrito y deja sus datos: el pedido queda PENDIENTE en la base de la web. No toca la base
 *   Delphi ni el stock: los precios salen del sistema y el vendedor decide si lo vende.
 * - El vendedor confirma con "Generar venta": se crea la venta en Delphi y se descuenta el stock. Con el módulo de
 *   caja se cobra en el momento con la forma de pago elegida; sin el módulo, la venta queda pendiente de cobro y
 *   la cajera la cobra en Caja → Cobros.
 */
class PedidosTienda
{
    public const MAX_PRODUCTOS = 30;
    public const MAX_CANTIDAD = 999;
    public const FORMAS_PAGO_CLIENTE = ['efectivo' => 'Efectivo', 'transferencia' => 'Transferencia'];

    /** Teléfono en dígitos con el código de Paraguay (0981 123456 → 595981123456). */
    public static function normalizarTelefono(string $tel): string
    {
        $d = preg_replace('/\D+/', '', $tel);
        if (str_starts_with($d, '00')) {
            $d = substr($d, 2);
        }
        if (str_starts_with($d, '0') && strlen($d) >= 9) {
            $d = '595' . substr($d, 1);
        } elseif (strlen($d) === 9 && str_starts_with($d, '9')) {
            $d = '595' . $d;
        }

        return $d;
    }

    /**
     * Registra el pedido del cliente. $datos ya validados (nombre, telefono, ruc, entrega_tipo, direccion_entrega,
     * forma_pago, observacion); $items = [codigo => cantidad].
     */
    public function crear(EcomConfig $tienda, array $datos, array $items): TiendaPedido
    {
        if (!$items) {
            throw new ReglaDeNegocio('Tu carrito está vacío.');
        }
        if (count($items) > self::MAX_PRODUCTOS) {
            throw new ReglaDeNegocio('El pedido admite hasta ' . self::MAX_PRODUCTOS . ' productos distintos.');
        }

        $catalogo = (new CatalogoTienda($tienda))->paraPedido(array_keys($items));

        $lineas = [];
        foreach ($items as $codigo => $cantidad) {
            $p = $catalogo[(string) $codigo] ?? null;
            if (!$p || $p['stock'] <= 0) {
                throw new ReglaDeNegocio(($p['nombre'] ?? 'Un producto de tu carrito') . ' ya no está disponible. Quitalo e intentá otra vez.');
            }
            $precio = ($p['mayorista'] && $cantidad >= $p['mayorista']['desde']) ? $p['mayorista']['precio'] : $p['precio'];
            $lineas[] = ['item' => (string) $codigo, 'descr' => mb_substr($p['nombre'], 0, 120), 'cantidad' => $cantidad, 'precio' => $precio, 'subtotal' => round($precio * $cantidad)];
        }
        $total = array_sum(array_column($lineas, 'subtotal'));

        return DB::transaction(function () use ($tienda, $datos, $lineas, $total) {
            $numero = (int) TiendaPedido::where('empresa_id', $tienda->empresa_id)->lockForUpdate()->max('numero') + 1;

            $pedido = TiendaPedido::create([
                'empresa_id'        => $tienda->empresa_id,
                'numero'            => $numero,
                'token'             => Str::random(32),
                'estado'            => 'pendiente',
                'nombre_cliente'    => $datos['nombre'],
                'telefono'          => self::normalizarTelefono($datos['telefono']),
                'ruc'               => ($datos['ruc'] ?? '') !== '' ? $datos['ruc'] : null,
                'entrega_tipo'      => $datos['entrega_tipo'] === 'envio' ? 'envio' : 'retiro',
                'direccion_entrega' => $datos['entrega_tipo'] === 'envio' ? $datos['direccion_entrega'] : null,
                'forma_pago'        => $datos['forma_pago'],
                'observacion'       => ($datos['observacion'] ?? '') !== '' ? $datos['observacion'] : null,
                'total'             => $total,
            ]);
            $pedido->items()->createMany($lineas);

            return $pedido;
        });
    }

    /**
     * El vendedor confirma el pedido: genera la venta en Delphi y descuenta el stock. $cobrar = forma de pago del
     * cobro (solo con módulo de caja); sin módulo de caja la venta queda pendiente de cobro.
     */
    public function generarVenta(TiendaPedido $pedido, ?User $user, ?string $cobrar = null): TiendaPedido
    {
        $empresa = Empresa::findOrFail($pedido->empresa_id);
        $venta   = new VentaDelphi($empresa);

        if ($venta->conCaja()) {
            $cobrar = $cobrar ?: $pedido->forma_pago;
            if (!isset(VentaDelphi::FORMAS_PAGO[$cobrar])) {
                throw new ReglaDeNegocio('Elegí la forma de pago del cobro.');
            }
        } else {
            $cobrar = null;
        }

        // Se "reclama" el pedido de forma atómica para que dos clics (o dos vendedores) no generen dos ventas
        $reclamado = TiendaPedido::whereKey($pedido->id)->where('estado', 'pendiente')->update(['estado' => 'procesando']);
        if (!$reclamado) {
            throw new ReglaDeNegocio('Este pedido ya fue procesado o no está pendiente.');
        }

        $pedido = $pedido->fresh('items');
        $tienda = EcomConfig::where('empresa_id', $pedido->empresa_id)->first();

        try {
            $r = $venta->registrar(
                $pedido->items->map(fn ($it) => ['item' => $it->item, 'descr' => $it->descr, 'cantidad' => $it->cantidad, 'precio' => $it->precio])->all(),
                (float) $pedido->total,
                ['nombre' => $pedido->nombre_cliente, 'telefono' => $pedido->telefono, 'direccion' => $pedido->direccion_entrega, 'ruc' => $pedido->ruc],
                $user,
                (array) ($tienda?->depositos ?? []),   // los mismos depósitos que muestra la tienda
                $cobrar,
                'Cliente tienda web',
            );
        } catch (Throwable $e) {
            TiendaPedido::whereKey($pedido->id)->update(['estado' => 'pendiente']);
            throw $e;
        }

        try {
            $pedido->update([
                'estado' => 'vendido', 'venta_invnr' => $r['invnr'], 'cliente_delphi' => $r['custnr'],
                'cobrado' => $r['cobrada'], 'forma_cobro' => $r['cobrada'] ? $cobrar : null,
                'vendido_at' => now(), 'gestionado_por' => $user?->id,
            ]);
        } catch (Throwable $e) {
            // La venta ya está en el sistema: dejar rastro para corregirlo a mano
            Log::critical("Tienda web: venta {$r['invnr']} creada para el pedido {$pedido->id} pero no se pudo marcar como vendido: " . $e->getMessage());
            throw $e;
        }

        return $pedido;
    }

    public function anular(TiendaPedido $pedido, ?User $user, string $motivo): void
    {
        $ok = TiendaPedido::whereKey($pedido->id)->where('estado', 'pendiente')->update([
            'estado' => 'anulado', 'motivo_anulacion' => mb_substr(trim($motivo), 0, 200), 'anulado_at' => now(), 'gestionado_por' => $user?->id,
        ]);

        if (!$ok) {
            throw new ReglaDeNegocio('Solo se pueden anular los pedidos pendientes.');
        }
    }
}
