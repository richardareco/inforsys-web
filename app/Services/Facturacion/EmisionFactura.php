<?php

namespace App\Services\Facturacion;

use App\Models\Empresa;
use App\Models\FacturaConfig;
use App\Models\FacturaElectronica;
use App\Models\User;
use App\Support\Ruc;
use Illuminate\Support\Facades\DB;

/**
 * Factura electrónica de una venta del POS con la API de InforSys, igual que el programa de Delphi (FACTEST):
 * - Numeración compartida con Delphi: tabla `timbrado`, fila con nro_sucursal = establecimiento y nro_expedicion = punto;
 *   `secuencia_actual` es el PRÓXIMO número a usar. Si ese número ya existe (lo usó Delphi u otra caja) la API responde
 *   DOCUMENT_EXISTS y se toma el siguiente.
 * - Al enviarse: invo1.nro_factura / cdc / estado_fac=1 / imp_factura=1 / grabada5 / grabada10 y una fila en factura1.
 * - El estado de SIFEN se consulta después (comando facturas:estado): aprobada → invo1.estado_fac = 2.
 * - Si no hubo respuesta se guarda el JSON exacto y se reenvía igual (la API es idempotente: no se duplica).
 *
 * Perfil de la API hoy: contado, PYG, IVA 5 o 10 (sin exentas), precios enteros con IVA incluido.
 */
class EmisionFactura
{
    private ?FacturaConfig $config;

    public function __construct(private Empresa $empresa)
    {
        $this->config = FacturaConfig::de($empresa);
    }

    public static function para(?Empresa $empresa): ?self
    {
        return $empresa ? new self($empresa) : null;
    }

    /** Apunta la conexión delphi a la base de la empresa (para el comando que corre fuera del panel). */
    public static function conectar(Empresa $e): void
    {
        if (config('database.connections.delphi.database') !== $e->db_name) {
            DB::purge('delphi');
            config(['database.connections.delphi.database' => $e->db_name]);
        }
    }

    private function db()
    {
        return DB::connection('delphi');
    }

    public function habilitada(): bool
    {
        return (bool) $this->config?->lista();
    }

    public function config(): ?FacturaConfig
    {
        return $this->config;
    }

    private function api(): ApiFactura
    {
        return new ApiFactura($this->config);
    }

    // ───────────────────────── Validación ─────────────────────────

    /** RUC válido del cliente (en Delphi a veces está sin DV y el DV aparte), o null. */
    public static function rucDe(?object $cliente): ?string
    {
        if (!$cliente) {
            return null;
        }
        $ruc = trim((string) ($cliente->ruc ?? ''));
        $dv = trim((string) ($cliente->ruc_dv ?? ''));
        // Con guion se valida tal cual; sin guion solo es RUC si Delphi guardó el DV aparte (si no, es una cédula:
        // un número sin guion puede "cuadrar" de casualidad leyendo su último dígito como DV)
        if (str_contains($ruc, '-')) {
            return Ruc::normalizar($ruc);
        }

        return $dv !== '' && ctype_digit($ruc) ? Ruc::normalizar($ruc . '-' . $dv) : null;
    }

    /**
     * Por qué no se puede facturar esta venta ([] = se puede). $lineas: [['item' => .., 'descr' => .., 'qty' => .., 'precio' => ..], ...]
     *
     * @return string[]
     */
    public function problemas(?string $custnr, array $lineas): array
    {
        if (!$this->habilitada()) {
            return ['La facturación electrónica no está configurada para esta empresa (Configuraciones → Facturación electrónica).'];
        }

        $p = [];
        $cliente = $custnr ? $this->db()->table('cliente')->where('custnr', $custnr)->first() : null;
        if (!self::rucDe($cliente)) {
            $nombre = trim((string) ($cliente->custname ?? '')) ?: 'Ocasional';
            $p[] = "El cliente {$nombre} no tiene un RUC válido. Elegí un cliente con RUC (con dígito verificador, ej. 80012345-6) o hacé un ticket.";
        }

        $codigos = array_values(array_unique(array_map(fn ($l) => (string) $l['item'], $lineas)));
        $iva = $this->ivas($codigos);
        $exentos = collect($lineas)->filter(fn ($l) => !in_array($iva[(string) $l['item']] ?? 0, [5, 10], true))
            ->map(fn ($l) => trim((string) ($l['descr'] ?? $l['item'])))->unique()->take(5)->values()->all();
        if (!$this->timbrado()) {
            $p[] = "No hay un timbrado cargado para el establecimiento {$this->config->establecimiento} y punto {$this->config->punto} (tabla timbrado).";
        }
        if ($exentos) {
            $p[] = 'La factura electrónica todavía no admite productos exentos (IVA 0): ' . implode(', ', $exentos) . '. Hacé un ticket o cargá el IVA del producto.';
        }
        if (!$lineas) {
            $p[] = 'La venta no tiene productos.';
        }

        return $p;
    }

    /** @return array<string,int> item => iva */
    private function ivas(array $codigos): array
    {
        if (!$codigos) {
            return [];
        }

        return $this->db()->table('items')->whereIn('item', $codigos)->pluck('iva', 'item')->map(fn ($v) => (int) $v)->all();
    }

    // ───────────────────────── Emisión ─────────────────────────

    /** Emite la factura de una venta ya registrada. Devuelve el registro local (ver su estado). */
    public function emitir(string $invnr, ?User $user = null): FacturaElectronica
    {
        $f = FacturaElectronica::firstOrNew(['empresa_id' => $this->empresa->id, 'invnr' => $invnr]);
        if ($f->exists && $f->estado !== 'ERROR') {
            return $f;     // ya se envió (o está sin confirmar: se reintenta igual, nunca con otro número)
        }

        $venta = $this->db()->table('invo1')->where('invnr', $invnr)->first() ?? throw new FacturaInvalida("No existe la venta {$invnr}.");
        $renglones = $this->db()->table('invo2')->where('invnr', $invnr)->get();
        $lineas = $renglones->map(fn ($r) => ['item' => (string) $r->item, 'descr' => (string) $r->descr, 'qty' => (float) $r->qty, 'precio' => (float) $r->precio])->all();
        if ($problemas = $this->problemas($venta->custnr, $lineas)) {
            throw new FacturaInvalida(implode(' ', $problemas));
        }

        $cliente = $this->db()->table('cliente')->where('custnr', $venta->custnr)->first();
        $f->fill(['estado' => 'PENDIENTE', 'custnr' => $venta->custnr, 'cliente' => mb_substr(trim((string) $cliente->custname), 0, 100),
            'ruc' => self::rucDe($cliente), 'user_id' => $user?->id ?? $f->user_id]);

        for ($intento = 0; $intento < 8; $intento++) {
            $n = $this->reservarNumero();
            $numero = $this->numero($n);
            [$doc, $total] = $this->documento($n, $venta, $cliente, $lineas);
            $f->fill(['numero' => $numero, 'payload' => json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'total' => $total,
                'respuesta_codigo' => null, 'respuesta_mensaje' => null]);
            $f->intentos++;
            $f->save();

            try {
                $r = $this->api()->emitir($doc, $this->clave($f));
            } catch (ApiFacturaError $e) {
                if (in_array($e->codigo, ['DOCUMENT_EXISTS', 'IDEMPOTENCY_CONFLICT'], true)) {
                    $f->numero = null;
                    $f->save();
                    continue;      // ese número ya existe en la API: el siguiente (la secuencia ya avanzó)
                }
                if ($e->incierto()) {
                    $f->update(['estado' => 'SIN_CONFIRMAR', 'respuesta_mensaje' => $e->getMessage(), 'enviada_at' => now()]);

                    return $f;
                }
                $this->liberarNumero($n);
                $f->update(['estado' => 'ERROR', 'numero' => null, 'respuesta_codigo' => $e->codigo, 'respuesta_mensaje' => $e->getMessage() . ($e->requestId ? " (solicitud {$e->requestId})" : '')]);

                return $f;
            }

            $this->registrarEnviada($f, $r);

            return $f;
        }

        $f->update(['estado' => 'ERROR', 'numero' => null, 'respuesta_mensaje' => 'No se encontró un número de factura libre. Revisá la secuencia actual del timbrado.']);

        return $f;
    }

    /** Reintento manual o del comando: sin confirmar → mismo JSON; error → se vuelve a armar con los datos actuales. */
    public function reintentar(FacturaElectronica $f, ?User $user = null): FacturaElectronica
    {
        if ($f->estado === 'ERROR') {
            return $this->emitir($f->invnr, $user);
        }
        if ($f->estado !== 'SIN_CONFIRMAR' || !$f->payload) {
            return $f;
        }

        $f->increment('intentos');
        try {
            $r = $this->api()->emitir(json_decode($f->payload, true), $this->clave($f));
        } catch (ApiFacturaError $e) {
            if ($e->incierto()) {
                $f->update(['respuesta_mensaje' => $e->getMessage()]);
            } else {
                // La API la rechazó sin registrarla: el número no se usó en SIFEN
                $f->update(['estado' => 'ERROR', 'respuesta_codigo' => $e->codigo, 'respuesta_mensaje' => $e->getMessage()]);
            }

            return $f;
        }
        $this->registrarEnviada($f, $r);

        return $f;
    }

    private function clave(FacturaElectronica $f): string
    {
        return 'web-' . $this->empresa->id . '-' . preg_replace('/[^A-Za-z0-9]/', '', $f->invnr) . '-' . str_replace('-', '', (string) $f->numero);
    }

    private function numero(int $n): string
    {
        return $this->config->establecimiento . '-' . $this->config->punto . '-' . str_pad((string) $n, 7, '0', STR_PAD_LEFT);
    }

    /** Fila de `timbrado` del establecimiento y punto configurados. */
    public function timbrado(): ?object
    {
        if (!$this->config) {
            return null;
        }
        try {
            return $this->db()->table('timbrado')
                ->where('nro_sucursal', $this->config->establecimiento)->where('nro_expedicion', $this->config->punto)
                ->orderByDesc('nro')->first();
        } catch (\Throwable) {
            return null;
        }
    }

    private function filaTimbrado()
    {
        $t = $this->timbrado() ?? throw new FacturaInvalida('No hay timbrado cargado para este establecimiento y punto.');

        return $this->db()->table('timbrado')->where('nro', $t->nro);
    }

    /** Toma el próximo número (timbrado.secuencia_actual) salteando los ya usados y lo avanza, con la fila bloqueada. */
    private function reservarNumero(): int
    {
        return $this->db()->transaction(function () {
            $actual = (int) $this->filaTimbrado()->lockForUpdate()->value('secuencia_actual');
            $n = max(1, $actual);
            while ($this->numeroUsado($n)) {
                $n++;
            }
            $this->filaTimbrado()->update(['secuencia_actual' => $n + 1]);

            return $n;
        });
    }

    private function numeroUsado(int $n): bool
    {
        $numero = $this->numero($n);

        return $this->db()->table('invo1')->where('nro_factura', $numero)->exists()
            || FacturaElectronica::where('empresa_id', $this->empresa->id)->where('numero', $numero)->exists();
    }

    /** Si la API rechazó el documento sin registrarlo, el número vuelve a quedar libre (si nadie tomó otro después). */
    private function liberarNumero(int $n): void
    {
        $this->filaTimbrado()->where('secuencia_actual', $n + 1)->update(['secuencia_actual' => $n]);
    }

    /** JSON del documento (contrato estricto de la API) y total facturado. */
    private function documento(int $n, object $venta, object $cliente, array $lineas): array
    {
        $iva = $this->ivas(array_map(fn ($l) => $l['item'], $lineas));
        $items = [];
        $total = 0;
        foreach ($lineas as $l) {
            if ($l['qty'] <= 0) {
                continue;
            }
            $cantidad = round($l['qty'], 4);
            $precio = (int) round($l['precio']);
            $total += (int) round($cantidad * $precio, 0, PHP_ROUND_HALF_UP);
            $items[] = [
                'codigo'         => $l['item'],
                'descripcion'    => mb_substr(trim($l['descr']) ?: $l['item'], 0, 500),
                'unidadMedida'   => 77,
                'cantidad'       => $cantidad,
                'precioUnitario' => $precio,
                'ivaTipo'        => 1,
                'ivaBase'        => 100,
                'iva'            => $iva[$l['item']] ?? 10,
                'numeroPedido'   => (string) $venta->invnr,
            ];
        }

        $ruc = self::rucDe($cliente);
        $email = mb_strtolower(trim((string) ($cliente->email ?? '')));
        $c = [
            'contribuyente'     => true,
            'ruc'               => $ruc,
            'razonSocial'       => mb_substr(trim((string) $cliente->custname), 0, 500),
            'tipoOperacion'     => 1,
            'tipoContribuyente' => Ruc::esJuridica($ruc) ? 2 : 1,
            'pais'              => 'PRY',
            'paisDescripcion'   => 'Paraguay',
            'codigo'            => (string) $cliente->custnr,
        ];
        $opcionales = [
            'nombreFantasia' => trim((string) ($cliente->shortname ?? '')),
            'email'          => filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '',
            'celular'        => trim((string) ($cliente->telef1 ?? '')),
            'telefono'       => trim((string) ($cliente->celular1 ?? '')),
            'direccion'      => trim((string) ($cliente->addr ?? '')),
        ];
        foreach ($opcionales as $k => $v) {
            if ($v !== '') {
                $c[$k] = mb_substr($v, 0, 500);
            }
        }
        foreach (['departamento' => 'departamento', 'distrito' => 'distrito', 'ciudad' => 'cod_ciudad'] as $k => $col) {
            if ((int) ($cliente->{$col} ?? 0) > 0) {
                $c[$k] = (int) $cliente->{$col};
            }
        }
        if (isset($c['direccion']) && trim((string) ($cliente->numero_casa ?? '')) !== '') {
            $c['numeroCasa'] = trim((string) $cliente->numero_casa);
        }

        $doc = [
            'tipoDocumento'   => 1,
            'establecimiento' => $this->config->establecimiento,
            'punto'           => $this->config->punto,
            'numero'          => str_pad((string) $n, 7, '0', STR_PAD_LEFT),
            'fecha'           => now('America/Asuncion')->format('Y-m-d\TH:i:s'),
            'tipoEmision'     => 1,
            'tipoTransaccion' => 1,
            'tipoImpuesto'    => 1,
            'moneda'          => 'PYG',
            'cliente'         => $c,
            'factura'         => ['presencia' => 1],
            'condicion'       => ['tipo' => 1, 'entregas' => [['tipo' => 1, 'monto' => (string) $total, 'moneda' => 'PYG']]],
            'items'           => $items,
        ];

        $vendedor = $venta->pernr ? $this->db()->table('personal')->where('pernr', $venta->pernr)->first() : null;
        $doc_ = preg_replace('/\D/', '', (string) ($vendedor->identidad ?? ''));
        if ($vendedor && $doc_ !== '') {
            $doc['usuario'] = ['documentoTipo' => 1, 'documentoNumero' => $doc_, 'nombre' => mb_substr(trim((string) $vendedor->pername), 0, 255), 'cargo' => 'Vendedor'];
        }

        return [$doc, $total];
    }

    /** La API la recibió: se deja la venta como la deja Delphi. */
    private function registrarEnviada(FacturaElectronica $f, array $r): void
    {
        $f->update([
            'cdc' => $r['cdc'], 'numero' => $r['numero'] ?: $f->numero, 'estado' => 'RECEIVED', 'enviada_at' => now(),
            'respuesta_codigo' => null, 'respuesta_mensaje' => 'Enviada. Esperando la aprobación de SIFEN.',
        ]);

        $doc = json_decode($f->payload, true);
        $g5 = $g10 = 0;
        foreach ($doc['items'] as $i) {
            $linea = (int) round($i['cantidad'] * $i['precioUnitario'], 0, PHP_ROUND_HALF_UP);
            $i['iva'] === 5 ? $g5 += $linea : $g10 += $linea;
        }

        $this->db()->table('invo1')->where('invnr', $f->invnr)->update([
            'nro_factura' => $f->numero, 'cdc' => $f->cdc, 'estado_fac' => 1, 'imp_factura' => 1,
            'grabada5' => $g5, 'grabada10' => $g10, 'fecha_fac' => today()->toDateString(),
        ]);

        try {
            if (!$this->db()->table('factura1')->where('invnr', $f->invnr)->exists()) {
                $this->db()->table('factura1')->insert([
                    'invnr' => $f->invnr, 'total' => $f->total, 'total_iva10' => $g10, 'total_iva5' => $g5, 'fecha' => today()->toDateString(),
                    'custnr' => $f->custnr, 'nro_factura' => $f->numero, 'Moneda' => 'GS', 'custname' => mb_substr((string) $f->cliente, 0, 50),
                    'ruc' => $f->ruc, 'cod_timbrado' => (int) ($this->timbrado()->nro ?? 1),
                ]);
            }
        } catch (\Throwable $e) {
            report($e);     // factura1 es un resumen para Delphi: si falla no se pierde la factura
        }
    }

    // ───────────────────────── Estado en SIFEN ─────────────────────────

    /** Consulta el estado de las facturas en curso y reintenta las que quedaron sin confirmar. Devuelve cuántas cambiaron. */
    public function actualizarEstados(bool $todas = false): int
    {
        if (!$this->habilitada()) {
            return 0;
        }
        $cambios = 0;

        $sinConfirmar = FacturaElectronica::where('empresa_id', $this->empresa->id)->where('estado', 'SIN_CONFIRMAR')
            ->when(!$todas, fn ($q) => $q->where('updated_at', '<', now()->subMinute()))->where('intentos', '<', 50)->get();
        foreach ($sinConfirmar as $f) {
            $cambios += $this->reintentar($f)->estado !== 'SIN_CONFIRMAR' ? 1 : 0;
        }

        $enCurso = FacturaElectronica::where('empresa_id', $this->empresa->id)->whereIn('estado', FacturaElectronica::EN_CURSO)->whereNotNull('cdc')
            ->when(!$todas, fn ($q) => $q->where(fn ($w) => $w->whereNull('consultada_at')->orWhere('consultada_at', '<', now()->subSeconds(50))))
            ->get()->keyBy('cdc');

        foreach ($enCurso->chunk(50) as $grupo) {
            try {
                $lista = $this->api()->estados($grupo->keys()->all());
            } catch (ApiFacturaError $e) {
                report($e);
                continue;
            }
            foreach ($lista as $d) {
                $f = $grupo->get($d['cdc'] ?? '');
                if (!$f) {
                    continue;
                }
                $estado = (string) ($d['estado'] ?? $f->estado);
                $aprobada = in_array($estado, ['APPROVED', 'APPROVED_WITH_OBSERVATION'], true);
                $cambios += $estado !== $f->estado ? 1 : 0;
                $f->update([
                    'estado' => $estado, 'consultada_at' => now(),
                    'respuesta_codigo' => $d['respuesta_codigo'] ?? null, 'respuesta_mensaje' => mb_substr((string) ($d['respuesta_mensaje'] ?? ''), 0, 500),
                    'aprobada_at' => $aprobada ? ($f->aprobada_at ?? now()) : null,
                ]);
                $this->db()->table('invo1')->where('invnr', $f->invnr)->update([
                    'estado_fac' => $aprobada ? 2 : ($estado === 'REJECTED' ? 0 : 1),
                    'Respuesta_codigo' => mb_substr((string) ($d['respuesta_codigo'] ?? ''), 0, 40),
                    'Respuesta_mensage' => mb_substr((string) ($d['respuesta_mensaje'] ?? ''), 0, 100),
                ]);
            }
        }

        return $cambios;
    }

    public function kude(FacturaElectronica $f, ?string $formato = null): string
    {
        if (!$f->cdc) {
            throw new FacturaInvalida('La factura todavía no tiene CDC.');
        }

        return $this->api()->kude($f->cdc, $formato ?: ($this->config->formato_kude ?: '80mm'));
    }
}
