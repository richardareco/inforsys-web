<?php

namespace App\Services\Terceros;

use App\Support\Ruc;

/**
 * Documento de un cliente o proveedor en las columnas de Delphi.
 * - RUC: ruc = «base-dv», ruc_dv = dv, contribuyente = 1 (la factura electrónica lo manda como contribuyente).
 * - Cédula / pasaporte / cédula extranjera: ruc = identidad = el número (así lo guardan Delphi y el POS y se busca por ruc),
 *   contribuyente = 0, tipo_documento según SIFEN (1 cédula, 2 pasaporte, 3 cédula extranjera).
 * - Sin documento: tipo_documento 5 (innominado).
 */
class Documento
{
    public const TIPOS = [
        'ruc'        => 'RUC',
        'ci'         => 'Cédula de identidad',
        'pasaporte'  => 'Pasaporte',
        'extranjero' => 'Cédula extranjera',
        'sin'        => 'Sin documento',
    ];

    private const SIFEN = ['ci' => 1, 'pasaporte' => 2, 'extranjero' => 3, 'sin' => 5];

    /** Lo que muestra el formulario a partir del registro: [tipo, numero]. */
    public static function leer(object|array $r): array
    {
        $r = (object) $r;
        $ruc = trim((string) ($r->ruc ?? ''));
        $dv = trim((string) ($r->ruc_dv ?? ''));
        $identidad = trim((string) ($r->identidad ?? ''));

        if (str_contains($ruc, '-') && ($n = Ruc::normalizar($ruc))) {
            return ['ruc', $n];
        }
        if ($ruc !== '' && $dv !== '' && ctype_digit($ruc) && ($n = Ruc::normalizar($ruc . '-' . $dv))) {
            return ['ruc', $n];
        }
        $numero = $identidad !== '' ? $identidad : rtrim($ruc, '-');
        if ($numero === '') {
            return [$ruc === '' && $identidad === '' && property_exists($r, 'tipo_documento') && (int) $r->tipo_documento === 5 ? 'sin' : 'ruc', ''];
        }
        $tipo = match ((int) ($r->tipo_documento ?? 1)) { 2 => 'pasaporte', 3 => 'extranjero', default => 'ci' };

        return [$tipo, $numero];
    }

    /**
     * Valida y devuelve las columnas a guardar. Lanza \InvalidArgumentException con el mensaje para el usuario.
     *
     * @param bool $sifen si la tabla tiene las columnas de factura electrónica (cliente sí, proveedor no)
     */
    public static function columnas(string $tipo, ?string $numero, bool $sifen = true): array
    {
        $numero = trim((string) $numero);
        if ($tipo !== 'ruc' && Ruc::pareceRuc($numero)) {
            $tipo = 'ruc';     // escribieron un RUC con guion en otro tipo: es RUC
        }

        if ($tipo === 'ruc') {
            if ($numero === '') {
                throw new \InvalidArgumentException('Escribí el RUC, o elegí otro tipo de documento.');
            }
            $ruc = Ruc::normalizar($numero) ?? throw new \InvalidArgumentException(Ruc::MENSAJE);
            $c = ['ruc' => $ruc];
            if ($sifen) {
                $c += ['ruc_dv' => (string) Ruc::dv(Ruc::base($ruc)), 'contribuyente' => 1, 'tipo_documento' => 1,
                    'tipo_contribuyente' => Ruc::esJuridica($ruc) ? 2 : 1, 'tipo_operacion' => 1];
            }

            return $c;
        }

        if ($tipo === 'sin') {
            return ['ruc' => null, 'identidad' => null] + ($sifen ? ['ruc_dv' => null, 'contribuyente' => 0, 'tipo_documento' => 5, 'tipo_contribuyente' => 1, 'tipo_operacion' => 2] : []);
        }

        if (!isset(self::SIFEN[$tipo])) {
            throw new \InvalidArgumentException('Elegí el tipo de documento.');
        }
        $numero = strtoupper(preg_replace('/[\s.]/', '', $numero));
        if ($numero === '') {
            throw new \InvalidArgumentException('Escribí el número de documento, o elegí «Sin documento».');
        }
        if ($tipo === 'ci' && !preg_match('/^\d{3,10}$/', $numero)) {
            throw new \InvalidArgumentException('La cédula lleva solo números (sin puntos ni guion).');
        }
        if (!preg_match('/^[A-Z0-9-]{3,20}$/', $numero)) {
            throw new \InvalidArgumentException('El número de documento solo puede tener letras y números.');
        }

        return ['ruc' => $numero, 'identidad' => $numero]
            + ($sifen ? ['ruc_dv' => null, 'contribuyente' => 0, 'tipo_documento' => self::SIFEN[$tipo], 'tipo_contribuyente' => 1, 'tipo_operacion' => 2] : []);
    }

    /** Variantes para buscar un documento sin importar guion ni DV: «80012345-6» también encuentra «80012345». */
    public static function claves(?string $ruc): array
    {
        $ruc = trim((string) $ruc);
        if ($ruc === '') {
            return [];
        }

        return array_values(array_unique([$ruc, Ruc::base($ruc)]));
    }
}
