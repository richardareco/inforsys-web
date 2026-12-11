<?php

namespace App\Services\Ventas;

use App\Filament\Pages\PosPage;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Presupuestos de Delphi (presupuesto1 / presupuesto2). El trigger de presupuesto1 genera presnr; el de update marca
 * los renglones como anulados al anular la cabecera. Solo un presupuesto activo (ni anulado ni convertido) se edita,
 * se anula o se pasa a ventas. Las líneas por metro van en metros (qty = cajas × pack) con el precio por m², igual
 * que en una venta, y guardan el pack en presupuesto2.pack.
 */
class RegistroPresupuesto
{
    public const MAX_LINEAS = 200;

    public function __construct(private ?User $user = null)
    {
    }

    private function db()
    {
        return DB::connection('delphi');
    }

    public static function estado(object $p): string
    {
        if ((int) ($p->anulado ?? 0) === 1) {
            return 'anulado';
        }

        return (int) ($p->cerrado ?? 0) === 1 ? 'convertido' : 'activo';
    }

    public function buscar(string $presnr): ?object
    {
        return $presnr === '' ? null : $this->db()->table('presupuesto1')->where('presnr', $presnr)->first();
    }

    /** Cabecera y líneas listas para editar o cargar en Ventas (las líneas por metro traen sus cajas). */
    public function leer(string $presnr): ?array
    {
        $p = $this->buscar($presnr);
        if (!$p) {
            return null;
        }

        $lineas = $this->db()->table('presupuesto2 as p')
            ->leftJoin('items as i', 'i.item', '=', 'p.item')
            ->where('p.presnr', $presnr)->where('p.anulado', 0)
            ->orderByRaw('COALESCE(p.seq, p.nro)')
            ->get(['p.item', 'p.descr', 'p.qty', 'p.precio', 'p.costo', 'p.pack', 'i.unit', 'i.pack as pack_actual'])
            ->map(function ($l) {
                $linea = ['item' => (string) $l->item, 'descr' => (string) $l->descr, 'qty' => (float) $l->qty,
                    'precio' => (float) $l->precio, 'costo' => (float) $l->costo];
                $pack = (float) ($l->pack ?: $l->pack_actual);
                if (PosPage::esMetro($l->unit) && $pack > 0) {
                    $linea['cajas'] = max(1, (int) round($l->qty / $pack));
                    $linea['pack'] = $pack;
                }

                return $linea;
            })->all();

        return ['cabecera' => $p, 'lineas' => $lineas];
    }

    /**
     * Crea (o reemplaza, si se pasa $presnr) un presupuesto. $cab: custnr, pernr, depo, obs, pdscto (0 a 100).
     * $lineas: item, descr, qty, precio (+ cajas y pack en las por metro). Devuelve el presnr.
     */
    public function guardar(array $cab, array $lineas, ?string $presnr = null): string
    {
        if (!$lineas) {
            throw new PresupuestoInvalido('Agregá al menos un producto.');
        }
        if (count($lineas) > self::MAX_LINEAS) {
            throw new PresupuestoInvalido('Un presupuesto admite hasta ' . self::MAX_LINEAS . ' productos.');
        }

        $custnr = trim((string) ($cab['custnr'] ?? ''));
        if ($custnr === '' || !$this->db()->table('cliente')->where('custnr', $custnr)->exists()) {
            throw new PresupuestoInvalido('Elegí un cliente.');
        }
        $pdscto = (int) round((float) ($cab['pdscto'] ?? 0));
        if ($pdscto < 0 || $pdscto > 100) {
            throw new PresupuestoInvalido('El descuento debe estar entre 0 y 100 %.');
        }
        $depo = trim((string) ($cab['depo'] ?? '')) ?: 'D01';
        // Un usuario con vendedor asignado siempre presupuesta a su nombre
        $pernr = $this->user?->personal_id ?: (trim((string) ($cab['pernr'] ?? '')) ?: null);
        $obs = mb_substr(trim((string) ($cab['obs'] ?? '')), 0, 200) ?: null;

        $renglones = $this->renglones($lineas);

        $subtotal = array_sum(array_map(fn ($r) => $r['qty'] * $r['precio'], $renglones));
        $dscto    = round($subtotal * $pdscto / 100);
        $total    = $subtotal - $dscto;
        $ctotal   = array_sum(array_map(fn ($r) => $r['qty'] * $r['costo'], $renglones));
        $grabada  = array_sum(array_map(fn ($r) => $r['iva'] > 0 ? $r['qty'] * $r['precio'] : 0, $renglones));

        $cabecera = [
            'custnr' => $custnr, 'pernr' => $pernr, 'depo' => $depo, 'obs' => $obs,
            'total' => $total, 'totalv' => $total, 'ctotal' => $ctotal, 'dscto' => $dscto, 'pdscto' => $pdscto,
            'items' => count($renglones), 'grabada' => $grabada, 'exenta' => $subtotal - $grabada,
            'tipo_moneda' => 'GS', 'pc_id' => 'WB', 'mod_user' => $this->usuario(),
        ];

        return $this->db()->transaction(function () use ($cabecera, $renglones, $presnr, $custnr, $pernr, $depo) {
            $hoy = today()->toDateString();

            if ($presnr !== null) {
                $p = $this->db()->table('presupuesto1')->where('presnr', $presnr)->lockForUpdate()->first();
                if (!$p) {
                    throw new PresupuestoInvalido('No se encontró el presupuesto.');
                }
                if (self::estado($p) !== 'activo') {
                    throw new PresupuestoInvalido('El presupuesto ya está ' . self::estado($p) . ': no se puede modificar.');
                }
                $this->db()->table('presupuesto1')->where('presnr', $presnr)->update($cabecera);
                $this->db()->table('presupuesto2')->where('presnr', $presnr)->delete();
            } else {
                $this->db()->table('presupuesto1')->insert($cabecera + [
                    'fecha' => $hoy, 'hora' => now()->format('H:i:s'), 'anulado' => 0, 'cerrado' => 0, 'enviado' => 0,
                ]);
                $nro = $this->db()->getPdo()->lastInsertId();
                $presnr = (string) $this->db()->table('presupuesto1')->where('nro', $nro)->value('presnr');
            }

            foreach ($renglones as $i => $r) {
                $this->db()->table('presupuesto2')->insert([
                    'presnr' => $presnr, 'item' => $r['item'], 'scode' => $r['scode'], 'descr' => $r['descr'],
                    'pack' => $r['pack'], 'qty' => $r['qty'], 'costo' => $r['costo'], 'precio' => $r['precio'],
                    'preciov' => $r['precio'], 'iva' => $r['iva'], 'fecha' => $hoy, 'depo' => $depo,
                    'pernr' => $pernr, 'custnr' => $custnr, 'seq' => $i + 1, 'anulado' => 0,
                    'pc_id' => 'WB', 'mod_user' => $this->usuario(),
                ]);
            }

            return $presnr;
        });
    }

    public function anular(string $presnr): void
    {
        $this->db()->transaction(function () use ($presnr) {
            $p = $this->db()->table('presupuesto1')->where('presnr', $presnr)->lockForUpdate()->first();
            if (!$p || self::estado($p) !== 'activo') {
                throw new PresupuestoInvalido('Solo se anula un presupuesto activo.');
            }
            // El trigger de presupuesto1 marca también los renglones
            $this->db()->table('presupuesto1')->where('presnr', $presnr)->update(['anulado' => 1, 'mod_user' => $this->usuario()]);
        });
    }

    /** Lo llama Ventas dentro de la transacción de la venta. */
    public function marcarConvertido(string $presnr): void
    {
        $this->db()->table('presupuesto1')->where('presnr', $presnr)->where('anulado', 0)->where('cerrado', 0)
            ->update(['cerrado' => 1, 'mod_user' => $this->usuario()]);
    }

    public static function validoHasta(object $p, $empresa): \Illuminate\Support\Carbon
    {
        return \Illuminate\Support\Carbon::parse($p->fecha)->addDays(max(1, (int) ($empresa?->presupuesto_validez ?? 15)));
    }

    /** Celular de Paraguay en formato internacional para wa.me (0981 123 456 → 595981123456). */
    public static function telefonoWhatsapp(?string $tel): ?string
    {
        $d = preg_replace('/\D/', '', (string) $tel);
        if (str_starts_with($d, '595')) {
            return strlen($d) >= 11 ? $d : null;
        }
        if (str_starts_with($d, '0')) {
            $d = substr($d, 1);
        }

        return strlen($d) >= 8 ? '595' . $d : null;
    }

    /** Texto para WhatsApp con el detalle del presupuesto (el PDF del panel pide iniciar sesión: no se manda el link). */
    public function mensajeWhatsapp(string $presnr, $empresa): ?array
    {
        $datos = $this->leer($presnr);
        if (!$datos) {
            return null;
        }
        $p = $datos['cabecera'];
        $c = $this->db()->table('cliente')->where('custnr', $p->custnr)->first(['custname', 'celular1', 'telef1']);
        $gs = fn ($n) => 'Gs. ' . number_format((float) $n, 0, ',', '.');

        $txt = 'Hola ' . trim((string) ($c->custname ?? '')) . ", le enviamos el presupuesto N° {$p->presnr}" . ($empresa?->nombre ? " de {$empresa->nombre}" : '') . ":\n\n";
        foreach ($datos['lineas'] as $l) {
            $cant = isset($l['cajas'])
                ? $l['cajas'] . ' caja(s) (' . PosPage::numero($l['qty']) . ' m²)'
                : PosPage::numero($l['qty']);
            $txt .= "• {$cant} × {$l['descr']}: " . $gs($l['qty'] * $l['precio']) . "\n";
        }
        if ((float) $p->dscto > 0) {
            $txt .= "\nDescuento ({$p->pdscto}%): -" . $gs($p->dscto);
        }
        $txt .= "\n*Total: " . $gs($p->total) . "*\n";
        $txt .= 'Válido hasta el ' . self::validoHasta($p, $empresa)->format('d/m/Y') . '.';
        if ($p->obs) {
            $txt .= "\n" . $p->obs;
        }

        return ['telefono' => self::telefonoWhatsapp($c->celular1 ?? null) ?? self::telefonoWhatsapp($c->telef1 ?? null), 'texto' => $txt];
    }

    /** Valida cada línea contra la base (producto, cantidad, precio mínimo del usuario) y toma los datos actuales. */
    private function renglones(array $lineas): array
    {
        $nivel = (int) ($this->user?->precio_minimo_permitido ?? 3);
        $nivel = in_array($nivel, [1, 2, 3], true) ? $nivel : 3;
        $porMetro = (bool) ($this->user?->empresa?->venta_por_medida ?? false);

        $codigos = array_values(array_unique(array_map(fn ($l) => (string) ($l['item'] ?? ''), $lineas)));
        $items = $this->db()->table('items')->whereIn('item', $codigos)
            ->get(['item', 'scode', 'descr', 'costo', 'precio1', 'precio2', 'precio3', 'iva', 'unit', 'pack'])->keyBy('item');

        $renglones = [];
        foreach ($lineas as $l) {
            $item = $items[(string) ($l['item'] ?? '')] ?? null;
            if (!$item) {
                throw new PresupuestoInvalido('Hay un producto que ya no existe: ' . ($l['descr'] ?? $l['item'] ?? '') . '.');
            }
            $precio = round((float) ($l['precio'] ?? 0), 4);
            $minimo = (float) $item->{'precio' . $nivel};
            if ($precio <= 0 || $precio < $minimo) {
                throw new PresupuestoInvalido("{$item->descr}: el precio mínimo para este usuario es Gs. " . number_format($minimo, 0, ',', '.') . '.');
            }

            $pack = (float) ($item->pack ?? 0);
            if ($porMetro && PosPage::esMetro($item->unit) && $pack > 0) {
                $cajas = (int) round((float) ($l['cajas'] ?? 0)) ?: (int) ceil(round((float) ($l['qty'] ?? 0) / $pack, 6));
                $qty = round(max(1, $cajas) * $pack, 4);
            } else {
                $pack = null;
                $qty = round((float) ($l['qty'] ?? 0), 4);
            }
            if ($qty <= 0 || $qty > 999999) {
                throw new PresupuestoInvalido("{$item->descr}: la cantidad no es válida.");
            }

            $renglones[] = [
                'item' => $item->item, 'scode' => $item->scode, 'descr' => mb_substr((string) ($item->descr ?? ''), 0, 50),
                'qty' => $qty, 'precio' => $precio, 'costo' => (float) $item->costo, 'iva' => (int) ($item->iva ?? 0), 'pack' => $pack,
            ];
        }

        return $renglones;
    }

    private function usuario(): ?string
    {
        return $this->user ? mb_substr((string) $this->user->name, 0, 10) : null;
    }
}
