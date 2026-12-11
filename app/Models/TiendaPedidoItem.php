<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TiendaPedidoItem extends Model
{
    protected $table = 'tienda_pedido_items';

    public $timestamps = false;

    protected $fillable = ['pedido_id', 'item', 'descr', 'cantidad', 'precio', 'subtotal'];

    protected $casts = ['cantidad' => 'float', 'precio' => 'float', 'subtotal' => 'float'];
}
