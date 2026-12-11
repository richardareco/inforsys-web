<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Renglón de una compra (tabla Delphi compra2). Sus triggers mueven el stock y actualizan el producto. */
class CompraItem extends Model
{
    protected $connection = 'delphi';
    protected $table      = 'compra2';
    protected $primaryKey = 'nro';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['qty' => 'float', 'costo' => 'float', 'precio1' => 'float', 'precio2' => 'float', 'precio3' => 'float'];
}
