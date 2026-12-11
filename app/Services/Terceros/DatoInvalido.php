<?php

namespace App\Services\Terceros;

/** Error de validación de un cliente o proveedor, con el campo del formulario al que corresponde. */
class DatoInvalido extends \RuntimeException
{
    public function __construct(string $mensaje, public readonly string $campo = 'documento')
    {
        parent::__construct($mensaje);
    }
}
