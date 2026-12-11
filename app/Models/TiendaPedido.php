<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Pedido hecho por un cliente desde el carrito de la tienda online. */
class TiendaPedido extends Model
{
    protected $table = 'tienda_pedidos';

    protected $fillable = [
        'empresa_id', 'numero', 'token', 'estado', 'nombre_cliente', 'telefono', 'ruc', 'entrega_tipo', 'direccion_entrega',
        'forma_pago', 'observacion', 'total', 'venta_invnr', 'cliente_delphi', 'cobrado', 'forma_cobro',
        'vendido_at', 'anulado_at', 'motivo_anulacion', 'gestionado_por',
    ];

    protected $casts = [
        'total'      => 'float',
        'cobrado'    => 'boolean',
        'vendido_at' => 'datetime',
        'anulado_at' => 'datetime',
    ];

    public const ESTADOS = ['pendiente' => 'Pendiente', 'procesando' => 'Procesando', 'vendido' => 'Venta generada', 'anulado' => 'Anulado'];

    public function items(): HasMany
    {
        return $this->hasMany(TiendaPedidoItem::class, 'pedido_id');
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function gestor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'gestionado_por');
    }

    public static function codigoDe(int $numero): string
    {
        return 'WEB-' . str_pad((string) $numero, 5, '0', STR_PAD_LEFT);
    }

    public function getCodigoAttribute(): string
    {
        return self::codigoDe((int) $this->numero);
    }

    /** Teléfono para mostrar: +595 981 555 444 (si no es de Paraguay, tal cual con el +). */
    public function telefonoLegible(): string
    {
        $d = $this->telefonoDigitos();

        return preg_match('/^595(\d{3})(\d{3})(\d{3})$/', $d, $m) ? "+595 {$m[1]} {$m[2]} {$m[3]}" : ($d !== '' ? '+' . $d : '');
    }

    /** Teléfono solo con dígitos, listo para wa.me / tel:. */
    public function telefonoDigitos(): string
    {
        return preg_replace('/\D+/', '', (string) $this->telefono);
    }
}
