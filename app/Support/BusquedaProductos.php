<?php

namespace App\Support;

/**
 * Búsqueda de productos compartida por Ventas (POS) y el listado de Productos: cada palabra tiene que aparecer en el
 * código, la referencia, el código de barras o la descripción, en cualquier parte y en cualquier orden
 * ("papas galhesa" encuentra "PAPAS FRITAS ... LA GALHESA"). Tildes y ñ dan igual (collation de la base).
 */
class BusquedaProductos
{
    /** @param \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder $query */
    public static function aplicar($query, string $texto, string $tabla = 'items')
    {
        foreach (self::palabras($texto) as $palabra) {
            $query->whereRaw(
                "CONCAT_WS(' ', {$tabla}.item, {$tabla}.scode, {$tabla}.scode1, {$tabla}.descr) LIKE ?",
                ['%' . addcslashes($palabra, '%_\\') . '%']
            );
        }

        return $query;
    }

    /** @return string[] */
    public static function palabras(string $texto): array
    {
        return array_values(array_filter(preg_split('/\s+/u', trim($texto)), fn ($p) => $p !== ''));
    }
}
