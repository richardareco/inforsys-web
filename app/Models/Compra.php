<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Compra a proveedor (cabecera, tabla Delphi compra1). */
class Compra extends Model
{
    protected $connection = 'delphi';
    protected $table      = 'compra1';
    protected $primaryKey = 'nro';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'fecha'       => 'date',
        'fecha_vncto' => 'date',
        'total'       => 'float',
        'saldo'       => 'float',
        'ttlpago'     => 'float',
        'anulado'     => 'boolean',
    ];

    public function lineas(): HasMany
    {
        return $this->hasMany(CompraItem::class, 'compnr', 'compnr');
    }

    public function esCredito(): bool
    {
        return (string) $this->tipo_compra === '2';
    }
}
