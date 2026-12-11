<?php

namespace App\Services\Ventas;

use App\Models\Empresa;
use App\Models\User;
use App\Services\WhatsApp\ReglaDeNegocio;
use Illuminate\Support\Facades\DB;

/**
 * Registra en la base Delphi una venta armada fuera del POS (pedidos de WhatsApp, pedidos de la tienda web).
 * Replica lo que hace el POS en una sola transacción: invo1 flag 4, invo2, descuento de stock en items e itemsdepo
 * y, solo si se pide cobrar y la empresa tiene el módulo de caja, el cobro en cajareg enlazado a la venta.
 * Sin cobro la venta queda pendiente de cobro (sin cajanr) y aparece en Caja → Cobros.
 */
class VentaDelphi
{
    public const FORMAS_PAGO = ['efectivo' => 'Efectivo', 'transferencia' => 'Transferencia', 'tarjeta' => 'Tarjeta'];

    public function __construct(private Empresa $empresa) {}

    public function conCaja(): bool
    {
        return (bool) ($this->empresa->modulo_caja_enabled ?? true);
    }

    /** Conexión a la base Delphi de la empresa (solo se reconecta si apunta a otra base). */
    public function db()
    {
        if (config('database.connections.delphi.database') !== $this->empresa->db_name) {
            DB::purge('delphi');
            config(['database.connections.delphi.database' => $this->empresa->db_name]);
        }

        return DB::connection('delphi');
    }

    /** Depósitos de los que sale el stock: los indicados o, si no hay, todos en orden. */
    public function depositos(array $preferidos = []): array
    {
        return array_values(array_filter(array_map('strval', $preferidos)))
            ?: $this->db()->table('deposito')->orderBy('deponr')->pluck('deponr')->map(fn ($d) => (string) $d)->all()
            ?: ['D01'];
    }

    /**
     * @param array<int, array{item: string, descr: string, cantidad: float, precio: float}> $items
     * @param array{nombre?: ?string, telefono?: ?string, direccion?: ?string, ruc?: ?string} $cliente
     * @param ?string $cobrar forma de pago del cobro (efectivo | transferencia | tarjeta); null = queda pendiente de cobro
     * @return array{invnr: string, custnr: string, cobrada: bool}
     */
    public function registrar(array $items, float $total, array $cliente, ?User $user, array $depos, ?string $cobrar, string $nombreCliente = 'Cliente'): array
    {
        if (!$items) {
            throw new ReglaDeNegocio('El pedido no tiene productos.');
        }

        $db       = $this->db();
        $depos    = $this->depositos($depos);
        $sinStock = (bool) ($this->empresa->permitir_venta_sin_stock ?? false);
        $cobrada  = $this->conCaja() && $cobrar !== null;

        $personal = (string) $user?->personal_id;
        $pernr = $personal !== '' && $db->table('personal')->where('pernr', $personal)->exists()
            ? $personal
            : (string) $db->table('personal')->orderBy('pernr')->value('pernr');

        $invnr = null;
        $custnr = null;

        $db->transaction(function () use ($items, $total, $cliente, $db, $depos, $sinStock, $cobrada, $cobrar, $pernr, $nombreCliente, &$invnr, &$custnr) {
            $custnr = $this->cliente($db, $cliente, $nombreCliente);
            $hoy    = today()->toDateString();
            $hora   = now()->format('H:i:s');

            // Líneas con el depósito del que sale cada cantidad (bloquea las filas de stock)
            $lineas = [];
            $costoTotal = 0.0;
            foreach ($items as $it) {
                $costo = (float) $db->table('items')->where('item', $it['item'])->value('costo');
                $restante = (float) $it['cantidad'];

                foreach ($depos as $i => $depo) {
                    if ($restante <= 0) {
                        break;
                    }
                    $disp   = (float) $db->table('itemsdepo')->where('item', $it['item'])->where('depo', $depo)->lockForUpdate()->value('qty');
                    $ultimo = $i === array_key_last($depos);
                    $toma   = $sinStock && $ultimo ? $restante : min($restante, max($disp, 0));
                    if ($toma > 0) {
                        $lineas[] = ['item' => $it['item'], 'descr' => $it['descr'], 'depo' => $depo, 'qty' => $toma, 'precio' => (float) $it['precio'], 'costo' => $costo];
                        $restante -= $toma;
                    }
                }

                if ($restante > 0.0005) {
                    throw new ReglaDeNegocio("No hay stock suficiente de {$it['descr']} para generar la venta (faltan " . rtrim(rtrim(number_format($restante, 3, '.', ''), '0'), '.') . ').');
                }
                $costoTotal += $costo * (float) $it['cantidad'];
            }

            // 1. Cabecera
            $db->table('invo1')->insert([
                'total'       => $total,
                'totalv'      => $total,
                'ctotal'      => $costoTotal,
                'flag'        => '4',
                'fecha'       => $hoy,
                'hora'        => $hora,
                'pernr'       => $pernr,
                'custnr'      => $custnr,
                'depo'        => $depos[0],
                'saldo'       => 0,
                'sta_num'     => '01',
                'sucursal_id' => 1,
            ]);

            $invnr = (string) $db->table('invo1')
                ->where('fecha', $hoy)->where('hora', $hora)->where('pernr', $pernr)->where('custnr', $custnr)->where('total', $total)
                ->orderByRaw('invnr DESC')->value('invnr');

            // 2. Detalle y 3. stock
            foreach ($lineas as $l) {
                $db->table('invo2')->insert([
                    'invnr' => $invnr, 'item' => $l['item'], 'descr' => $l['descr'], 'depo' => $l['depo'],
                    'qty' => $l['qty'], 'precio' => $l['precio'], 'costo' => $l['costo'], 'flag' => '3', 'fecha' => $hoy,
                ]);
                $db->table('items')->where('item', $l['item'])->decrement('stock', $l['qty']);
                $db->table('itemsdepo')->where('item', $l['item'])->where('depo', $l['depo'])->decrement('qty', $l['qty']);
            }

            // 4. Cobro en caja (solo con el módulo activo); si no, queda pendiente para la cajera
            if ($cobrada) {
                $db->table('cajareg')->insert([
                    'fecha' => $hoy, 'totalus' => $total, 'total' => $total,
                    'paygs' => $cobrar === 'efectivo' ? $total : 0,
                    'paytr' => $cobrar === 'transferencia' ? $total : 0,
                    'paytj' => $cobrar === 'tarjeta' ? $total : 0,
                    'ctotal' => $costoTotal, 'sta_num' => '01', 'op' => 'PC', 'flag' => 1, 'tipo_moneda' => 'GS',
                ]);
                $nro    = $db->getPdo()->lastInsertId();
                $cajanr = $db->table('cajareg')->where('nro', $nro)->value('cajanr');
                $db->table('invo1')->where('invnr', $invnr)->update(['cajanr' => $cajanr]);
            }
        });

        return ['invnr' => (string) $invnr, 'custnr' => (string) $custnr, 'cobrada' => $cobrada];
    }

    /** Cliente del sistema: por RUC, luego por teléfono; si no existe se crea con los datos del pedido. */
    private function cliente($db, array $c, string $nombrePorDefecto): string
    {
        $ruc = trim((string) ($c['ruc'] ?? ''));
        if ($ruc !== '') {
            $fila = $db->table('cliente')->where('ruc', $ruc)->first();
            if ($fila) {
                return (string) $fila->custnr;
            }
        }

        $tel = preg_replace('/\D+/', '', (string) ($c['telefono'] ?? ''));
        $fin = substr($tel, -9);
        if (strlen($fin) >= 8) {
            foreach (['telef1', 'telef2', 'telef3', 'celular1', 'celular2'] as $col) {
                $fila = $db->table('cliente')
                    ->whereRaw("REPLACE(REPLACE(REPLACE(REPLACE(REPLACE({$col}, ' ', ''), '-', ''), '+', ''), '(', ''), ')', '') LIKE ?", ['%' . $fin])
                    ->first();
                if ($fila) {
                    return (string) $fila->custnr;
                }
            }
        }

        $nuevo = (new \App\Services\Terceros\RegistroCliente)->siguienteCodigo();
        $direccion = trim((string) ($c['direccion'] ?? ''));

        $db->table('cliente')->insert([
            'custnr'   => $nuevo,
            'custname' => mb_substr(trim((string) ($c['nombre'] ?? '')) ?: $nombrePorDefecto, 0, 50),
            'addr'     => $direccion !== '' ? mb_substr($direccion, 0, 80) : null,
            'telef1'   => $tel !== '' ? '+' . $tel : null,
            'ruc'      => $ruc !== '' ? $ruc : null,
        ]);

        return $nuevo;
    }
}
