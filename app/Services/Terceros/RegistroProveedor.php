<?php

namespace App\Services\Terceros;

use App\Models\Proveedor;
use App\Models\User;
use App\Support\Ruc;
use Illuminate\Support\Facades\DB;

/**
 * Alta, edición y baja de proveedores (tabla `proveedor` de Delphi). Los triggers solo agregan ciudad y país a `sist`.
 * La deuda la manejan las compras y los pagos (cuentas_apagar): acá solo se muestra.
 */
class RegistroProveedor
{
    public const TIPOS_DOC = ['ruc' => 'RUC', 'ci' => 'Cédula de identidad', 'extranjero' => 'Documento extranjero', 'sin' => 'Sin documento'];

    private function db()
    {
        return DB::connection('delphi');
    }

    /** Ciudades ya usadas (tabla sist, como Delphi) para sugerir al escribir. */
    public function ciudades(): array
    {
        try {
            return $this->db()->table('sist')->where('sis_nro', '002')->orderBy('sis_descr2')->pluck('sis_descr2')
                ->map(fn ($c) => trim((string) $c))->filter()->unique()->values()->all();
        } catch (\Throwable) {
            return [];
        }
    }

    public function formulario(Proveedor $p): array
    {
        [$tipo, $numero] = Documento::leer($p->getAttributes());
        if ($tipo === 'pasaporte') {
            $tipo = 'extranjero';
        }

        return array_merge($p->getAttributes(), [
            'tipo_doc'  => $tipo,
            'documento' => $numero,
            'activo'    => $p->activo === null ? true : (bool) $p->activo,
            'obs'       => $p->obs === null ? null : mb_convert_encoding((string) $p->obs, 'UTF-8', 'UTF-8'),
        ]);
    }

    /** @throws DatoInvalido */
    public function guardar(array $d, ?Proveedor $actual = null, ?User $user = null): Proveedor
    {
        $nombre = mb_strtoupper(trim(preg_replace('/\s+/', ' ', (string) ($d['suppname'] ?? ''))), 'UTF-8');
        if ($nombre === '') {
            throw new DatoInvalido('Escribí el nombre o la razón social.', 'suppname');
        }

        try {
            $doc = Documento::columnas((string) ($d['tipo_doc'] ?? 'ruc'), $d['documento'] ?? null, false);
        } catch (\InvalidArgumentException $e) {
            throw new DatoInvalido($e->getMessage(), 'documento');
        }
        if (!empty($doc['ruc']) && (!$actual || trim((string) $actual->ruc) !== $doc['ruc']) && ($otro = $this->conDocumento($doc['ruc'], $actual?->nro))) {
            throw new DatoInvalido("Ya está registrado: {$otro->suppname} (código {$otro->suppnr}) tiene ese documento.", 'documento');
        }

        $email = mb_strtolower(trim((string) ($d['email'] ?? '')));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new DatoInvalido('El correo no es válido.', 'email');
        }

        $fila = $doc + [
            'suppname'       => mb_substr($nombre, 0, 50),
            'shortname'      => $this->texto($d['shortname'] ?? null, 20),
            'contacto'       => $this->texto($d['contacto'] ?? null, 30),
            'telef1'         => $this->texto($d['telef1'] ?? null, 20),
            'celular1'       => $this->texto($d['celular1'] ?? null, 20),
            'email'          => $email === '' ? null : mb_substr($email, 0, 50),
            'website'        => $this->texto($d['website'] ?? null, 50),
            'addr'           => $this->texto($d['addr'] ?? null, 80),
            'ciudad'         => ($c = $this->texto($d['ciudad'] ?? null, 50)) === null ? null : mb_strtoupper($c, 'UTF-8'),
            'pais'           => $this->texto($d['pais'] ?? null, 50) ?? 'Paraguay',
            'plazo_credito'  => max(0, min(9999, (int) ($d['plazo_credito'] ?? 0))),
            'limite_credito' => max(0, round((float) ($d['limite_credito'] ?? 0))),
            'activo'         => !array_key_exists('activo', $d) || $d['activo'] ? 1 : 0,
            'obs'            => $this->texto($d['obs'] ?? null, 2000),
            'mod_user'       => $user ? mb_substr(mb_strtoupper($user->name), 0, 10) : null,
        ];

        return $this->db()->transaction(function () use ($fila, $actual) {
            if ($actual) {
                $this->db()->table('proveedor')->where('nro', $actual->nro)->update($fila);

                return Proveedor::findOrFail($actual->nro);
            }
            $fila['suppnr'] = $this->siguienteCodigo();

            return Proveedor::findOrFail($this->db()->table('proveedor')->insertGetId($fila, 'nro'));
        });
    }

    public function conDocumento(string $ruc, ?int $salvoNro = null): ?object
    {
        $claves = Documento::claves($ruc);

        return $this->db()->table('proveedor')
            ->where(fn ($w) => $w->whereIn('ruc', $claves)->orWhereIn('identidad', $claves)->orWhere('ruc', 'like', addcslashes(Ruc::base($ruc), '%_\\') . '-_'))
            ->when($salvoNro, fn ($q) => $q->where('nro', '<>', $salvoNro))
            ->first(['nro', 'suppnr', 'suppname']);
    }

    /** Código nuevo como el trigger de Delphi (nro siguiente, 3 dígitos; más si ya pasó 999), saltando los usados. */
    public function siguienteCodigo(): string
    {
        $n = (int) $this->db()->table('proveedor')->max('nro') + 1;
        do {
            $codigo = str_pad((string) $n++, 3, '0', STR_PAD_LEFT);
        } while ($this->db()->table('proveedor')->where('suppnr', $codigo)->exists());

        return $codigo;
    }

    public function motivoParaNoEliminar(Proveedor $p): ?string
    {
        if (abs((float) $p->deuda) > 0.009) {
            return 'Tiene deuda pendiente.';
        }
        foreach (['compra1' => 'Tiene compras registradas.', 'cuentas_apagar' => 'Tiene pagos registrados.', 'items' => 'Hay productos que lo tienen como proveedor.'] as $t => $motivo) {
            try {
                if ($this->db()->table($t)->where('suppnr', $p->suppnr)->exists()) {
                    return $motivo;
                }
            } catch (\Throwable) {
            }
        }

        return null;
    }

    private function texto($v, int $max): ?string
    {
        $v = trim(preg_replace('/\s+/', ' ', (string) $v));

        return $v === '' ? null : mb_substr($v, 0, $max);
    }
}
