<?php

namespace App\Services\Compras;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Compras de mercaderías en la base Delphi (compra1 / compra2), respetando sus triggers:
 *
 * - compra1 (BEFORE INSERT) genera el número de compra (compnr).
 * - compra2 (AFTER INSERT) hace todo lo del stock: suma items.stock e itemsdepo del depósito, registra itemsmov, suma
 *   stk_contable solo si la compra tiene comprobante, y ACTUALIZA el producto con lo que trae el renglón (costo,
 *   precios 1-6, IVA, categoría, descripción, unidad...). Por eso cada renglón copia los datos actuales del producto
 *   y solo cambia lo que el usuario editó (cantidad, costo y precios 1-3): así no se borra nada del producto.
 * - compra1 (AFTER UPDATE anulado=1) anula los renglones (devuelven el stock), resta el total de proveedor.deuda y
 *   borra el pago de contado (caja_central_movimientos o banco_mov).
 *
 * Contado: saldo 0 y el pago sale como Delphi (efectivo → egreso en caja central; transferencia → banco_mov, que por
 * trigger descuenta el saldo de la cuenta). Crédito: saldo = total. La web NO toca proveedor.deuda al guardar.
 */
class RegistroCompra
{
    /** Marca de las compras cargadas desde la web (compra1.pc_id): al anularlas se compensa la deuda del proveedor. */
    public const PC_WEB = 'WB';

    public const FORMAS_PAGO = ['1' => 'Efectivo', '2' => 'Transferencia'];

    /** Campos del producto que el renglón copia tal cual (el trigger de compra2 los vuelve a escribir en items). */
    private const CAMPOS_PRODUCTO = [
        'scode', 'scode1', 'descr', 'grupnr', 'unit', 'pack', 'costo_caja', 'precio4', 'precio5', 'precio6', 'precioc',
        'vta_caja', 'iva', 'fcosto', 'fecha_vncto', 'dias_garantia', 'pp1', 'pp2', 'pp3', 'is_res',
    ];

    private function db()
    {
        return DB::connection('delphi');
    }

    private static function usuario(?User $user): string
    {
        return mb_strtoupper(mb_substr(trim((string) ($user?->name ?? 'WEB')), 0, 10));
    }

    // ─────────────────────────── Consultas para la pantalla ───────────────────────────

    /** @return array<string, string> suppnr => nombre (RUC) */
    public function buscarProveedores(string $texto, int $limite = 30): array
    {
        $texto = trim($texto);
        $q = $this->db()->table('proveedor')->whereRaw("TRIM(COALESCE(suppnr, '')) <> ''")
            ->where(fn ($w) => $w->whereNull('activo')->orWhere('activo', '<>', 0))
            ->orderBy('suppname')->limit($limite);
        if ($texto !== '') {
            $like = '%' . addcslashes($texto, '%_\\') . '%';
            $q->where(fn ($w) => $w->where('suppname', 'like', $like)->orWhere('ruc', 'like', $like)->orWhere('suppnr', $texto));
        }

        return $q->get(['suppnr', 'suppname', 'ruc'])
            ->mapWithKeys(fn ($p) => [(string) $p->suppnr => trim($p->suppname . ($p->ruc ? ' (RUC ' . $p->ruc . ')' : ''))])->all();
    }

    public function proveedor(?string $suppnr): ?object
    {
        return $suppnr ? $this->db()->table('proveedor')->where('suppnr', $suppnr)->first() : null;
    }

    /** @return array<string, string> */
    public function depositos(): array
    {
        return $this->db()->table('deposito')->orderBy('deponr')->get(['deponr', 'depo_nombre'])
            ->mapWithKeys(fn ($d) => [(string) $d->deponr => trim($d->deponr . ' - ' . $d->depo_nombre, ' -')])->all();
    }

    /** Cuentas bancarias para pagar por transferencia: "cuentanr|bancnr" => "Banco - titular". */
    public function cuentasBanco(): array
    {
        try {
            return $this->db()->table('banco_cuenta')
                ->leftJoin('banco', 'banco.bancnr', '=', 'banco_cuenta.bancnr')
                ->orderBy('banco_cuenta.nro')
                ->get(['banco_cuenta.cuentanr', 'banco_cuenta.bancnr', 'banco_cuenta.nombre_titular', 'banco.banco_nombre'])
                ->mapWithKeys(fn ($c) => [$c->cuentanr . '|' . $c->bancnr => trim(($c->banco_nombre ?: 'Banco ' . $c->bancnr) . ' - ' . ($c->nombre_titular ?: 'Cuenta ' . $c->cuentanr), ' -')])
                ->all();
        } catch (\Throwable) {
            return [];   // la base no tiene bancos
        }
    }

    /** Productos para agregar a la compra (por código, código de barras, referencia o descripción). */
    public function buscarProductos(string $texto, string $depo, int $limite = 15): array
    {
        $texto = trim($texto);
        if (mb_strlen($texto) < 2) {
            return [];
        }

        $q = $this->db()->table('items')
            ->select('item', 'scode', 'scode1', 'descr', 'unit', 'costo', 'precio1', 'precio2', 'precio3')
            ->selectRaw('COALESCE((SELECT qty FROM itemsdepo WHERE itemsdepo.item = items.item AND itemsdepo.depo = ?), 0) AS stock_depo', [$depo])
            ->whereRaw("TRIM(COALESCE(items.item, '')) <> ''");

        $esCodigo = !str_contains($texto, ' ') && preg_match('/\d/', $texto);
        $q->where(function ($w) use ($texto, $esCodigo) {
            if ($esCodigo) {
                $w->where('item', $texto)->orWhere('scode1', $texto)->orWhere('scode', $texto);
            }
            $w->orWhere(function ($d) use ($texto) {
                foreach (array_slice(preg_split('/\s+/u', $texto, -1, PREG_SPLIT_NO_EMPTY), 0, 5) as $palabra) {
                    $d->where('descr', 'like', '%' . addcslashes($palabra, '%_\\') . '%');
                }
            });
        });

        return $q->orderByRaw('CASE WHEN item = ? OR scode1 = ? OR scode = ? THEN 0 ELSE 1 END', [$texto, $texto, $texto])
            ->orderBy('descr')->limit($limite)->get()
            ->map(fn ($r) => [
                'item' => (string) $r->item, 'descr' => trim((string) $r->descr), 'barra' => (string) $r->scode1, 'unit' => (string) $r->unit,
                'costo' => (float) $r->costo, 'precio1' => (float) $r->precio1, 'precio2' => (float) $r->precio2, 'precio3' => (float) $r->precio3,
                'stock' => (float) $r->stock_depo,
                'exacto' => in_array($texto, [(string) $r->item, (string) $r->scode1, (string) $r->scode], true),
            ])->all();
    }

    /** Renglón nuevo con los datos actuales del producto (costo y precios precargados). */
    public function lineaDe(string $item): ?array
    {
        $r = $this->db()->table('items')->where('item', $item)->first(['item', 'descr', 'scode1', 'unit', 'costo', 'precio1', 'precio2', 'precio3']);

        return $r ? [
            'item' => (string) $r->item, 'descr' => trim((string) $r->descr), 'barra' => (string) $r->scode1, 'unit' => (string) $r->unit,
            'qty' => 1, 'costo' => (float) $r->costo, 'costo_ant' => (float) $r->costo,
            'precio1' => (float) $r->precio1, 'precio2' => (float) $r->precio2, 'precio3' => (float) $r->precio3,
        ] : null;
    }

    /** @return array<string, string> */
    public function categorias(): array
    {
        return $this->db()->table('grupo')->orderBy('descr')->pluck('descr', 'grupnr')
            ->mapWithKeys(fn ($d, $g) => [(string) $g => trim((string) $d) ?: (string) $g])->all();
    }

    // ─────────────────────────── Alta de producto ───────────────────────────

    /**
     * Registra un producto que todavía no existe (stock 0: el stock entra con la compra).
     * $d: descr, scode1 (código de barras), scode (referencia), grupnr, unit, iva, costo, precio1-3.
     *
     * @return string código del producto
     */
    public function crearProducto(array $d, ?User $user): string
    {
        $descr = mb_strtoupper(trim((string) ($d['descr'] ?? '')));
        if (mb_strlen($descr) < 2) {
            throw new CompraInvalida('Escribí la descripción del producto.');
        }
        $barra = trim((string) ($d['scode1'] ?? ''));
        $ref = trim((string) ($d['scode'] ?? ''));

        return $this->db()->transaction(function () use ($d, $descr, $barra, $ref, $user) {
            foreach (array_filter([$barra, $ref]) as $codigo) {
                $existe = $this->db()->table('items')->where(fn ($w) => $w->where('scode1', $codigo)->orWhere('scode', $codigo)->orWhere('item', $codigo))
                    ->value('descr');
                if ($existe !== null) {
                    throw new CompraInvalida("El código {$codigo} ya es del producto " . trim($existe) . '. Buscalo y agregalo a la compra.');
                }
            }

            // Mismo criterio que Productos: último código numérico + 1, con 7 dígitos
            $ultimo = (int) $this->db()->table('items')->lockForUpdate()->selectRaw('MAX(CAST(item AS UNSIGNED)) AS m')->value('m');
            $codigo = str_pad((string) ($ultimo + 1), 7, '0', STR_PAD_LEFT);

            $this->db()->table('items')->insert([
                'item'    => $codigo,
                'descr'   => mb_substr($descr, 0, 85),
                'scode1'  => $barra !== '' ? mb_substr($barra, 0, 20) : null,
                'scode'   => $ref !== '' ? mb_substr($ref, 0, 20) : null,
                'grupnr'  => ($d['grupnr'] ?? '') !== '' ? $d['grupnr'] : null,
                'unit'    => ($d['unit'] ?? '') !== '' ? mb_substr((string) $d['unit'], 0, 10) : null,
                'iva'     => in_array((int) ($d['iva'] ?? 10), [0, 5, 10], true) ? (int) ($d['iva'] ?? 10) : 10,
                'costo'   => (float) ($d['costo'] ?? 0),
                'rcosto'  => (float) ($d['costo'] ?? 0),
                'acosto'  => (float) ($d['costo'] ?? 0),
                'precio1' => (float) ($d['precio1'] ?? 0),
                'precio2' => (float) ($d['precio2'] ?? 0),
                'precio3' => (float) ($d['precio3'] ?? 0),
                'stock'   => 0,
                'activo'  => 1,
                'usuario' => self::usuario($user),
            ]);

            return $codigo;
        });
    }

    // ─────────────────────────── Registrar la compra ───────────────────────────

    /**
     * @param array{suppnr: string, comprobante?: ?string, timbrado?: ?string, fecha: string, depo: string, condicion: string,
     *              forma_pago?: ?string, cuenta?: ?string, referencia?: ?string, vencimiento?: ?string, obs?: ?string} $cab
     * @param array<int, array{item: string, qty: float, costo: float, precio1: float, precio2: float, precio3: float}> $lineas
     * @return array{nro: int, compnr: string, total: float}
     */
    public function registrar(array $cab, array $lineas, ?User $user): array
    {
        $db = $this->db();
        $c = $this->validarCabecera($cab);
        $lineas = $this->validarLineas($lineas);

        $total = round(array_sum(array_map(fn ($l) => $l['qty'] * $l['costo'], $lineas)));
        if ($total <= 0) {
            throw new CompraInvalida('El total de la compra tiene que ser mayor a cero.');
        }
        $credito = $c['condicion'] === 'credito';
        $usuario = self::usuario($user);

        $nro = null;
        $compnr = null;

        $db->transaction(function () use ($db, $c, $lineas, $total, $credito, $usuario, &$nro, &$compnr) {
            // Cabecera: el número de compra lo genera el trigger
            $db->table('compra1')->insert([
                'comprobante'   => $c['comprobante'],
                'timbrado'      => $c['timbrado'],
                'suppnr'        => $c['proveedor']->suppnr,
                'total'         => $total,
                'total0'        => $total,
                'depo'          => $c['depo'],
                'fecha'         => $c['fecha'],
                'saldo'         => $credito ? $total : 0,
                'ttlpago'       => $credito ? 0 : $total,
                'fecha_vncto'   => $c['vencimiento'],
                'plazo_credito' => $c['plazo'],
                'tipo_compra'   => $credito ? '2' : '1',
                'forma_pago'    => $credito ? '1' : $c['forma_pago'],
                'usuario'       => $usuario,
                'mod_user'      => $usuario,
                'items'         => count($lineas),
                'ttlcaja'       => count($lineas),
                'obs'           => $c['obs'],
                'pc_id'         => self::PC_WEB,
                'origen'        => 1,
            ]);
            $nro = (int) $db->getPdo()->lastInsertId();
            $compnr = (string) $db->table('compra1')->where('nro', $nro)->value('compnr');
            if ($compnr === '') {
                throw new \RuntimeException('La base no generó el número de compra.');
            }

            // Renglones: el trigger de compra2 suma el stock y actualiza el producto
            foreach ($lineas as $l) {
                $p = (array) $db->table('items')->where('item', $l['item'])->lockForUpdate()->first();
                $fila = array_intersect_key($p, array_flip(self::CAMPOS_PRODUCTO));
                $db->table('compra2')->insert(array_merge($fila, [
                    'compnr'  => $compnr,
                    'item'    => $l['item'],
                    'suppnr'  => $c['proveedor']->suppnr,
                    'costo'   => $l['costo'],
                    'rcosto'  => $l['costo'],
                    'acosto'  => $l['costo'],
                    'xacosto' => $l['costo'],
                    'precio1' => $l['precio1'],
                    'precio2' => $l['precio2'],
                    'precio3' => $l['precio3'],
                    'qty'     => $l['qty'],
                    'pcs'     => $l['qty'],
                    'fecha'   => $c['fecha'],
                    'depo'    => $c['depo'],
                    'mod_user' => $usuario,
                ]));
            }

            // Pago de contado, igual que Delphi
            if (!$credito) {
                $prov = trim((string) $c['proveedor']->suppname);
                if ($c['forma_pago'] === '1') {
                    $db->table('caja_central_movimientos')->insert([
                        'tipo' => 'Egreso', 'origen' => 'Compras', 'descripcion' => mb_substr('Compra contado Prov. ' . $prov, 0, 80),
                        'monto_guarani' => -$total, 'usuario' => $usuario, 'fecha' => now()->format('Y-m-d H:i:s'), 'estado' => 'Activo', 'id_origen' => (string) $nro,
                    ]);
                } else {
                    [$cuentanr, $bancnr] = $c['cuenta'];
                    $saldo = (float) $db->table('banco_cuenta')->where('cuentanr', $cuentanr)->where('bancnr', $bancnr)->value('saldo');
                    $db->table('banco_mov')->insert([
                        'cuentanr' => $cuentanr, 'bancnr' => $bancnr, 'monto' => $total,
                        'obs' => mb_substr('Compra Contado, Prov. ' . $prov . ($c['comprobante'] ? ' Factura:' . $c['comprobante'] : ''), 0, 100),
                        'referencia' => $c['referencia'], 'flag' => '1', 'conciliado' => 0, 'tipo' => 'S', 'categoria' => 'Compras',
                        'fecha' => $c['fecha'], 'hora' => now()->format('H:i:s'), 'saldo' => $saldo - $total,
                        'usuario' => $usuario, 'origen' => 'compras', 'id_origen' => (string) $nro,
                    ]);
                }
            }
        });

        return ['nro' => (int) $nro, 'compnr' => (string) $compnr, 'total' => (float) $total];
    }

    private function validarCabecera(array $cab): array
    {
        $prov = $this->proveedor(trim((string) ($cab['suppnr'] ?? '')));
        if (!$prov) {
            throw new CompraInvalida('Elegí el proveedor.');
        }

        try {
            $fecha = Carbon::parse((string) ($cab['fecha'] ?? ''))->startOfDay();
        } catch (\Throwable) {
            throw new CompraInvalida('La fecha de compra no es válida.');
        }
        if ($fecha->gt(today())) {
            throw new CompraInvalida('La fecha de compra no puede ser futura.');
        }

        $depo = (string) ($cab['depo'] ?? '');
        if (!$this->db()->table('deposito')->where('deponr', $depo)->exists()) {
            throw new CompraInvalida('Elegí el depósito donde entra la mercadería.');
        }

        $comprobante = trim((string) ($cab['comprobante'] ?? ''));
        $timbrado = trim((string) ($cab['timbrado'] ?? ''));
        if (!empty($cab['con_factura'])) {
            if (!preg_match('/^\d{3}-\d{3}-\d{7}$/', $comprobante)) {
                throw new CompraInvalida('Escribí el número de factura con el formato 001-001-0000123.');
            }
            if ($timbrado !== '' && !preg_match('/^\d{8}$/', $timbrado)) {
                throw new CompraInvalida('El timbrado tiene 8 dígitos.');
            }
            $repetida = $this->db()->table('compra1')->where('suppnr', $prov->suppnr)->where('comprobante', $comprobante)
                ->where(fn ($w) => $w->whereNull('anulado')->orWhere('anulado', 0))->exists();
            if ($repetida) {
                throw new CompraInvalida("La factura {$comprobante} de este proveedor ya está cargada.");
            }
        } else {
            $comprobante = '';
            $timbrado = '';
        }

        $condicion = ($cab['condicion'] ?? '') === 'credito' ? 'credito' : 'contado';
        $forma = (string) ($cab['forma_pago'] ?? '1');
        $cuenta = null;
        $vencimiento = $fecha->toDateString();
        $plazo = 0;

        if ($condicion === 'contado') {
            if (!isset(self::FORMAS_PAGO[$forma])) {
                throw new CompraInvalida('Elegí la forma de pago.');
            }
            if ($forma === '2') {
                $partes = explode('|', (string) ($cab['cuenta'] ?? ''), 2);
                if (count($partes) !== 2 || !$this->db()->table('banco_cuenta')->where('cuentanr', $partes[0])->where('bancnr', $partes[1])->exists()) {
                    throw new CompraInvalida('Elegí la cuenta bancaria de la transferencia.');
                }
                $cuenta = $partes;
            }
        } else {
            try {
                $v = Carbon::parse((string) ($cab['vencimiento'] ?? ''))->startOfDay();
            } catch (\Throwable) {
                throw new CompraInvalida('Indicá la fecha de vencimiento del crédito.');
            }
            if ($v->lt($fecha)) {
                throw new CompraInvalida('El vencimiento no puede ser anterior a la fecha de compra.');
            }
            $vencimiento = $v->toDateString();
            $plazo = min(9999, (int) $fecha->diffInDays($v));
        }

        return [
            'proveedor' => $prov, 'fecha' => $fecha->toDateString(), 'depo' => $depo,
            'comprobante' => $comprobante !== '' ? $comprobante : null, 'timbrado' => $timbrado !== '' ? $timbrado : null,
            'condicion' => $condicion, 'forma_pago' => $forma, 'cuenta' => $cuenta, 'vencimiento' => $vencimiento, 'plazo' => $plazo,
            'referencia' => mb_substr(trim((string) ($cab['referencia'] ?? '')), 0, 30) ?: null,
            'obs' => mb_substr(trim((string) ($cab['obs'] ?? '')), 0, 500) ?: null,
        ];
    }

    private function validarLineas(array $lineas): array
    {
        if (!$lineas) {
            throw new CompraInvalida('Agregá al menos un producto a la compra.');
        }
        if (count($lineas) > 300) {
            throw new CompraInvalida('Una compra admite hasta 300 renglones.');
        }

        $num = fn ($v) => is_numeric($v) ? (float) $v : (float) str_replace(['.', ','], ['', '.'], (string) $v);
        $salida = [];
        foreach (array_values($lineas) as $i => $l) {
            $item = trim((string) ($l['item'] ?? ''));
            $nombre = trim((string) ($l['descr'] ?? '')) ?: $item;
            if ($item === '' || !$this->db()->table('items')->where('item', $item)->exists()) {
                throw new CompraInvalida("El producto del renglón " . ($i + 1) . " no existe.");
            }
            $qty = round($num($l['qty'] ?? 0), 3);
            $costo = round($num($l['costo'] ?? 0), 4);
            if ($qty <= 0) {
                throw new CompraInvalida("Indicá la cantidad de {$nombre}.");
            }
            if ($costo < 0) {
                throw new CompraInvalida("El costo de {$nombre} no puede ser negativo.");
            }
            $precios = [];
            foreach (['precio1', 'precio2', 'precio3'] as $k) {
                $precios[$k] = max(0, round($num($l[$k] ?? 0), 4));
            }
            $salida[] = ['item' => $item, 'qty' => $qty, 'costo' => $costo] + $precios;
        }

        return $salida;
    }

    // ─────────────────────────── Anular ───────────────────────────

    /** Anula la compra: los triggers devuelven el stock y borran el pago de contado. */
    public function anular(int $nro, string $motivo, ?User $user): void
    {
        $motivo = mb_substr(trim($motivo), 0, 200);
        if ($motivo === '') {
            throw new CompraInvalida('Escribí el motivo de la anulación.');
        }
        $db = $this->db();

        $db->transaction(function () use ($db, $nro, $motivo, $user) {
            $c = $db->table('compra1')->where('nro', $nro)->lockForUpdate()->first();
            if (!$c) {
                throw new CompraInvalida('La compra no existe.');
            }
            if ((int) $c->anulado === 1) {
                throw new CompraInvalida('La compra ya está anulada.');
            }
            if ((string) $c->tipo_compra === '2' && ((float) $c->ttlpago > 0 || $db->table('cuentas_apagar')->where('compnr', $c->compnr)->exists())) {
                throw new CompraInvalida('La compra a crédito ya tiene pagos registrados: anulá primero los pagos desde el sistema.');
            }

            // El trigger borra la transferencia de banco_mov, pero no devuelve el saldo de la cuenta: se devuelve acá
            if ((string) $c->tipo_compra === '1' && (string) $c->forma_pago === '2') {
                foreach ($db->table('banco_mov')->where('origen', 'compras')->where('id_origen', (string) $nro)->get() as $m) {
                    if ((string) $m->tipo === 'S') {
                        $db->table('banco_cuenta')->where('cuentanr', $m->cuentanr)->where('bancnr', $m->bancnr)->increment('saldo', (float) $m->monto);
                    }
                }
            }

            $db->table('compra1')->where('nro', $nro)->update([
                'anulado' => 1, 'motivo_anulacion' => $motivo, 'mod_user' => self::usuario($user),
            ]);

            // El trigger resta el total de la deuda del proveedor; la web nunca la sumó, así que se compensa
            if ((string) $c->pc_id === self::PC_WEB && $c->suppnr) {
                $db->table('proveedor')->where('suppnr', $c->suppnr)->increment('deuda', (float) $c->total);
            }
        });
    }
}
