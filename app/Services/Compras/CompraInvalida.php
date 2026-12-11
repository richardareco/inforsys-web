<?php

namespace App\Services\Compras;

/** Regla de negocio de compras no cumplida: el mensaje es apto para mostrarle al usuario. */
class CompraInvalida extends \RuntimeException
{
}
