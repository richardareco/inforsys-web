<?php

namespace App\Support;

/** RUC de Paraguay (SET): base de 5 a 8 dígitos + guion + dígito verificador (módulo 11). */
class Ruc
{
    public const MENSAJE = 'El RUC debe tener el formato de Paraguay: número base de 5 a 8 dígitos, guion y dígito verificador (ej. 80012345-6).';

    public static function dv(string $base): int
    {
        $k = 2;
        $t = 0;
        for ($i = strlen($base) - 1; $i >= 0; $i--) {
            $t += (int) $base[$i] * $k;
            $k = $k >= 11 ? 2 : $k + 1;
        }
        $r = $t % 11;

        return $r > 1 ? 11 - $r : 0;
    }

    /** «80012345-6» (acepta sin guion, con espacios o puntos) o null si no es un RUC válido. */
    public static function normalizar(?string $s): ?string
    {
        $s = trim(preg_replace('/[\s.]/', '', (string) $s));
        if (preg_match('/^(\d{5,8})-(\d)$/', $s, $m) || preg_match('/^(\d{5,8})(\d)$/', $s, $m)) {
            return self::dv($m[1]) === (int) $m[2] ? $m[1] . '-' . $m[2] : null;
        }

        return null;
    }

    /** ¿Lo escrito tiene forma de RUC (con guion)? Sirve para pasar el tipo de documento a RUC solo. */
    public static function pareceRuc(?string $s): bool
    {
        return (bool) preg_match('/^\d{5,8}-\d$/', trim(preg_replace('/[\s.]/', '', (string) $s)));
    }

    public static function base(string $ruc): string
    {
        return explode('-', $ruc)[0];
    }

    /** Persona jurídica: los RUC de empresas empiezan en 80 (o 50 entidades sin fines de lucro, 90 extranjeras). */
    public static function esJuridica(string $ruc): bool
    {
        $b = self::base($ruc);

        return strlen($b) === 8 && in_array(substr($b, 0, 2), ['80', '50', '90'], true);
    }
}
