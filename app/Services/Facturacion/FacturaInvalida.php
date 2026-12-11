<?php

namespace App\Services\Facturacion;

/** La venta no se puede facturar (cliente sin RUC, productos exentos, sin configuración…). */
class FacturaInvalida extends \RuntimeException
{
}
