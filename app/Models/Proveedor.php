<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Proveedor de la base Delphi (tabla `proveedor`). Se guarda con Services/Terceros/RegistroProveedor. */
class Proveedor extends Model
{
    protected $connection = 'delphi';
    protected $table = 'proveedor';
    protected $primaryKey = 'nro';
    public $timestamps = false;
    protected $guarded = [];

    protected $casts = [
        'activo'         => 'boolean',
        'deuda'          => 'float',
        'credito'        => 'float',
        'limite_credito' => 'float',
        'plazo_credito'  => 'integer',
    ];
}
