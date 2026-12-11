<?php

namespace App\Services\Facturacion;

use App\Models\FacturaConfig;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Cliente de la API de facturación electrónica de InforSys (docs/api-referencia.md del proyecto Inforsys_factura).
 * La dirección base es fija: solo cambia el nombre de la empresa en la API. La API key nunca sale del servidor.
 */
class ApiFactura
{
    public const BASE = 'https://factura.inforsyspdv.com/api/';

    public function __construct(private FacturaConfig $config)
    {
    }

    private function http(int $timeout): PendingRequest
    {
        $empresa = rawurlencode(trim((string) $this->config->empresa_api));

        return Http::baseUrl(self::BASE . $empresa)
            ->withToken(trim((string) $this->config->api_key))
            ->withOptions(['allow_redirects' => false])
            ->acceptJson()->asJson()
            ->connectTimeout(10)->timeout($timeout);
    }

    /** GET /test → ['tenant' => ..., 'environment' => 'test'|'production'] */
    public function probar(): array
    {
        return $this->json(fn () => $this->http(20)->get('/test'));
    }

    /**
     * POST /lote/create con un lote de una factura.
     *
     * @return array{cdc: string, numero: string, fechaFirma: ?string, repetida: bool}
     */
    public function emitir(array $documento, string $clave): array
    {
        $r = $this->enviar(fn () => $this->http(120)->withHeaders(['Idempotency-Key' => $clave])->post('/lote/create', [$documento]));
        $de = $r->json('result.deList.0');
        if (!is_array($de) || !preg_match('/^\d{44}$/', (string) ($de['cdc'] ?? ''))) {
            throw new ApiFacturaError('La API respondió sin el CDC de la factura.', 0);
        }

        return ['cdc' => $de['cdc'], 'numero' => (string) ($de['numero'] ?? ''), 'fechaFirma' => $de['fechaFirma'] ?? null, 'repetida' => $r->status() === 200];
    }

    /** POST /de/estado (hasta 50 CDC) → lista deList. */
    public function estados(array $cdcs): array
    {
        $r = $this->json(fn () => $this->http(60)->post('/de/estado', ['cdcList' => array_map(fn ($c) => ['cdc' => $c], array_values($cdcs))]));

        return (array) ($r['deList'] ?? []);
    }

    /** GET /de/{cdc}/kude → bytes del PDF. */
    public function kude(string $cdc, string $formato): string
    {
        $r = $this->enviar(fn () => $this->http(60)->accept('application/pdf')->get('/de/' . rawurlencode($cdc) . '/kude', ['formato' => $formato]));

        return $r->body();
    }

    private function json(callable $llamada): array
    {
        return (array) $this->enviar($llamada)->json();
    }

    private function enviar(callable $llamada): Response
    {
        try {
            /** @var Response $r */
            $r = $llamada();
        } catch (ConnectionException $e) {
            throw new ApiFacturaError('No hubo respuesta del servicio de facturación (' . $e->getMessage() . ').', 0);
        }

        if ($r->successful()) {
            return $r;
        }

        $codigo = $r->json('code');
        $mensaje = $r->json('message');
        if (!$mensaje && is_array($r->json('issues'))) {
            $mensaje = collect($r->json('issues'))->map(fn ($i) => implode('.', (array) ($i['path'] ?? [])) . ': ' . ($i['message'] ?? ''))->take(3)->implode(' · ');
        }
        $mensaje = $mensaje ?: ($r->status() === 401 ? 'Empresa o API key inválida.' : 'Error HTTP ' . $r->status() . ' del servicio de facturación.');

        throw new ApiFacturaError(mb_substr((string) $mensaje, 0, 480), $r->status(), $codigo ? (string) $codigo : null, $r->json('requestId'));
    }
}
