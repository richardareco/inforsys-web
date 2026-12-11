<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Item extends Model
{
    protected $connection = 'delphi';
    protected $table     = 'items';
    protected $primaryKey = 'item';
    public    $incrementing = false;
    protected $keyType    = 'string';
    public    $timestamps  = false;

    protected $fillable = [
        'item',
        'scode',
        'scode1',
        'descr',
        'costo',
        'acosto',
        'precio1',
        'precio2',
        'precio3',
        'grupnr',
        'iva',
        'unit',
        'pack',
    ];

    public function images()
    {
        return $this->hasMany(ItemImage::class, 'item', 'item');
    }

    /** Ficha comercial (items_ficha). Solo existe en las bases que tienen esa tabla: ver FichaProducto::tablaExiste(). */
    public function ficha()
    {
        return $this->hasOne(ItemFicha::class, 'item', 'item');
    }

    /** Secciones de información extra que la empresa agregó a la ficha (tabla propia de la web, por empresa). */
    public function infoExtra()
    {
        return $this->hasOne(ProductoInfoExtra::class, 'item', 'item')->where('empresa_id', ProductoInfoExtra::empresaActualId());
    }

    public function depos()
    {
        return $this->hasMany(ItemDepo::class, 'item', 'item');
    }

    public function getTotalStockAttribute()
    {
        return $this->depos()->sum('qty') ?? 0;
    }
}
