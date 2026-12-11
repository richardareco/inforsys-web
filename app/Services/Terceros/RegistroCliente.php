<?php

namespace App\Services\Terceros;

use App\Models\Cliente;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Alta, edición y baja de clientes (tabla `cliente` de Delphi). Los triggers de `cliente` solo agregan la ciudad y el
 * país a `sist` y, si la deuda queda en 0, marcan las ventas a crédito como pagadas: no tocan nada de lo que carga la web.
 */
class RegistroCliente
{
    public const PRECIOS = ['1' => 'Precio 1', '2' => 'Precio 2', '3' => 'Precio 3'];

    private function db()
    {
        return DB::connection('delphi');
    }

    // ───────────── Listas para el formulario ─────────────

    public function departamentos(): array
    {
        return $this->tabla('departamentos', 'Cod_Departamento', 'Descripcion');
    }

    public function distritos(?int $departamento): array
    {
        return $departamento ? $this->tabla('distritos', 'cod_distrito', 'Descripcion', ['cod_departamento' => $departamento]) : [];
    }

    public function ciudades(?int $distrito): array
    {
        return $distrito ? $this->tabla('ciudad', 'cod_ciudad', 'descripcion', ['Cod_distrito' => $distrito]) : [];
    }

    private function tabla(string $t, string $clave, string $texto, array $donde = []): array
    {
        try {
            return $this->db()->table($t)->where($donde)->orderBy($texto)->pluck($texto, $clave)
                ->map(fn ($v) => mb_convert_case(trim((string) $v), MB_CASE_TITLE, 'UTF-8'))->all();
        } catch (\Throwable) {
            return [];    // base sin las tablas de factura electrónica
        }
    }

    public function vendedores(): array
    {
        try {
            return $this->db()->table('personal')->where(fn ($w) => $w->whereNull('activo')->orWhere('activo', '<>', 0))
                ->orderBy('pername')->pluck('pername', 'pernr')->map(fn ($v) => trim((string) $v))->all();
        } catch (\Throwable) {
            return $this->db()->table('personal')->orderBy('pername')->pluck('pername', 'pernr')->all();
        }
    }

    // ───────────── Formulario ↔ tabla ─────────────

    /** Datos para llenar el formulario de edición. */
    public function formulario(Cliente $c): array
    {
        [$tipo, $numero] = Documento::leer($c->getAttributes());

        return array_merge($c->getAttributes(), [
            'tipo_doc'  => $tipo,
            'documento' => $numero,
            'activo'    => $c->activo === null ? true : (bool) $c->activo,
            'defprecio' => in_array((string) $c->defprecio, ['1', '2', '3'], true) ? (string) $c->defprecio : '3',
            'obs'       => $c->obs === null ? null : mb_convert_encoding((string) $c->obs, 'UTF-8', 'UTF-8'),
        ]);
    }

    /**
     * Valida y guarda. $actual = null para un cliente nuevo.
     *
     * @throws DatoInvalido
     */
    public function guardar(array $d, ?Cliente $actual = null, ?User $user = null): Cliente
    {
        $nombre = mb_strtoupper(trim(preg_replace('/\s+/', ' ', (string) ($d['custname'] ?? ''))), 'UTF-8');
        if ($nombre === '') {
            throw new DatoInvalido('Escribí el nombre o la razón social.', 'custname');
        }

        try {
            $doc = Documento::columnas((string) ($d['tipo_doc'] ?? 'ruc'), $d['documento'] ?? null);
        } catch (\InvalidArgumentException $e) {
            throw new DatoInvalido($e->getMessage(), 'documento');
        }
        if (!empty($doc['ruc']) && $this->documentoCambio($doc['ruc'], $actual) && ($otro = $this->conDocumento($doc['ruc'], $actual?->nro))) {
            throw new DatoInvalido("Ya está registrado: {$otro->custname} (código {$otro->custnr}) tiene ese documento.", 'documento');
        }

        $email = mb_strtolower(trim((string) ($d['email'] ?? '')));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new DatoInvalido('El correo no es válido.', 'email');
        }

        $ciudad = null;
        if (!empty($d['cod_ciudad'])) {
            $ciudad = $this->ciudades((int) ($d['distrito'] ?? 0))[(int) $d['cod_ciudad']] ?? null;
        }

        $fila = $doc + [
            'custname'         => mb_substr($nombre, 0, 50),
            'shortname'        => $this->texto($d['shortname'] ?? null, 40),
            'contacto'         => $this->texto($d['contacto'] ?? null, 30),
            'telef1'           => $this->texto($d['telef1'] ?? null, 20),
            'celular1'         => $this->texto($d['celular1'] ?? null, 20),
            'email'            => $email === '' ? null : mb_substr($email, 0, 50),
            'fecha_nacimiento' => $d['fecha_nacimiento'] ?? null ?: null,
            'addr'             => $this->texto($d['addr'] ?? null, 80),
            'numero_casa'      => $this->texto($d['numero_casa'] ?? null, 4) ?? '0',
            'barrio'           => $this->texto($d['barrio'] ?? null, 20),
            'departamento'     => ($d['departamento'] ?? null) ?: null,
            'distrito'         => ($d['departamento'] ?? null) ? (($d['distrito'] ?? null) ?: null) : null,
            'cod_ciudad'       => ($d['distrito'] ?? null) ? (($d['cod_ciudad'] ?? null) ?: null) : null,
            'defprecio'        => in_array((string) ($d['defprecio'] ?? ''), ['1', '2', '3'], true) ? (string) $d['defprecio'] : '3',
            'plazo_credito'    => max(0, min(9999, (int) ($d['plazo_credito'] ?? 0))),
            'limite_credito'   => max(0, round((float) ($d['limite_credito'] ?? 0))),
            'pernr'            => ($d['pernr'] ?? null) ?: null,
            'activo'           => !array_key_exists('activo', $d) || $d['activo'] ? 1 : 0,
            'obs'              => $this->texto($d['obs'] ?? null, 2000),
            'mod_user'         => $this->usuario($user),
        ];
        if ($ciudad !== null) {
            $fila['ciudad'] = mb_strtoupper($ciudad, 'UTF-8');
        }

        return $this->db()->transaction(function () use ($fila, $actual) {
            if ($actual) {
                $this->db()->table('cliente')->where('nro', $actual->nro)->update($fila);

                return Cliente::findOrFail($actual->nro);
            }

            $fila += ['custnr' => $this->siguienteCodigo(), 'fecha' => today()->toDateString(), 'pais' => 'Paraguay', 'cod_pais' => 'PRY'];
            $nro = $this->db()->table('cliente')->insertGetId($fila, 'nro');

            return Cliente::findOrFail($nro);
        });
    }

    private function documentoCambio(string $ruc, ?Cliente $actual): bool
    {
        return !$actual || trim((string) $actual->ruc) !== $ruc;
    }

    /** Otro cliente con el mismo documento (con o sin DV). */
    public function conDocumento(string $ruc, ?int $salvoNro = null): ?object
    {
        $claves = Documento::claves($ruc);

        return $this->db()->table('cliente')
            ->where(fn ($w) => $w->whereIn('ruc', $claves)->orWhereIn('identidad', $claves)
                ->orWhere('ruc', 'like', addcslashes(\App\Support\Ruc::base($ruc), '%_\\') . '-_'))
            ->when($salvoNro, fn ($q) => $q->where('nro', '<>', $salvoNro))
            ->first(['nro', 'custnr', 'custname']);
    }

    /** Código nuevo: como el trigger de Delphi (nro siguiente con 4 dígitos), saltando los que ya existan. */
    public function siguienteCodigo(): string
    {
        $n = (int) $this->db()->table('cliente')->max('nro') + 1;
        do {
            $codigo = str_pad((string) $n++, 4, '0', STR_PAD_LEFT);
        } while ($this->db()->table('cliente')->where('custnr', $codigo)->exists());

        return $codigo;
    }

    // ───────────── Baja ─────────────

    /** Por qué no se puede borrar (o null si se puede). Si tiene movimientos se desactiva en lugar de borrarse. */
    public function motivoParaNoEliminar(Cliente $c): ?string
    {
        if (stripos((string) $c->custname, 'OCASIONAL') !== false) {
            return 'Es el cliente ocasional que usa el punto de venta.';
        }
        if (abs((float) $c->deuda) > 0.009 || abs((float) $c->saldo) > 0.009) {
            return 'Tiene saldo pendiente.';
        }
        if ($this->db()->table('invo1')->where('custnr', $c->custnr)->exists()) {
            return 'Tiene ventas registradas.';
        }
        try {
            if ($this->db()->table('cuentas_acobrar')->where('custnr', $c->custnr)->exists()) {
                return 'Tiene cobros registrados.';
            }
        } catch (\Throwable) {
        }

        return null;
    }

    private function texto($v, int $max): ?string
    {
        $v = trim(preg_replace('/\s+/', ' ', (string) $v));

        return $v === '' ? null : mb_substr($v, 0, $max);
    }

    public function usuario(?User $u): ?string
    {
        return $u ? mb_substr(mb_strtoupper($u->name), 0, 10) : null;
    }
}
