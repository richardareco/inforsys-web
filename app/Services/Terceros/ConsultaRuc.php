<?php

namespace App\Services\Terceros;

use App\Support\Ruc;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Razón social de un RUC en el servicio público turuc.com.py (el mismo que usa Delphi). Solo se usa si la empresa lo
 * activó en Configuraciones. La URL es fija (no configurable) y solo se envía el número de RUC.
 */
class ConsultaRuc
{
    private const URL = 'https://turuc.com.py/api/contribuyente/';
    public const MAX_POR_HORA = 40;

    public static function habilitada(): bool
    {
        return (bool) (Auth::user()?->empresa?->consulta_ruc ?? false);
    }

    /**
     * @return array{ok: bool, nombre?: string, ruc?: string, activo?: bool, estado?: string, mensaje?: string}
     */
    public function consultar(string $ruc): array
    {
        $ruc = Ruc::normalizar($ruc);
        if (!$ruc) {
            return ['ok' => false, 'mensaje' => Ruc::MENSAJE];
        }

        $clave = 'consulta-ruc:' . (Auth::id() ?? request()->ip());
        if (RateLimiter::tooManyAttempts($clave, self::MAX_POR_HORA)) {
            return ['ok' => false, 'mensaje' => 'Hiciste muchas consultas seguidas. Esperá un rato o escribí el nombre a mano.'];
        }
        RateLimiter::hit($clave, 3600);

        try {
            $r = Http::timeout(7)->connectTimeout(5)->withOptions(['allow_redirects' => false])->acceptJson()->get(self::URL . $ruc);
        } catch (\Throwable) {
            return ['ok' => false, 'mensaje' => 'No se pudo consultar el RUC ahora. Escribí el nombre a mano.'];
        }

        $d = $r->json('data');
        if (!$r->successful() || !is_array($d) || trim((string) ($d['razonSocial'] ?? '')) === '') {
            return ['ok' => false, 'mensaje' => $r->status() === 400 || $r->successful()
                ? "La SET no tiene registrado el RUC {$ruc}. Revisá el número o escribí el nombre a mano."
                : 'No se pudo consultar el RUC ahora. Escribí el nombre a mano.'];
        }

        $estado = strtoupper(trim(strip_tags((string) ($d['estado'] ?? ''))));

        return [
            'ok'     => true,
            'ruc'    => $ruc,
            'nombre' => mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags((string) $d['razonSocial']))), 0, 50),
            'estado' => $estado,
            'activo' => $estado === '' || $estado === 'ACTIVO',
        ];
    }
}
