<?php

namespace App\Services\Facturacion;

/** Respuesta de error de la API de facturación (o falta de respuesta: status 0). */
class ApiFacturaError extends \RuntimeException
{
    public function __construct(
        string $mensaje,
        public readonly int $status = 0,
        public readonly ?string $codigo = null,
        public readonly ?string $requestId = null,
    ) {
        parent::__construct($mensaje);
    }

    /** Sin respuesta, corte o error del servidor: la factura pudo haber quedado registrada → reintentar igual. */
    public function incierto(): bool
    {
        return $this->status === 0 || $this->status >= 500;
    }
}
