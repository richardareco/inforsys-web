<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Conexión de una empresa con la API de facturación electrónica de InforSys. */
class FacturaConfig extends Model
{
    protected $table = 'factura_config';

    protected $fillable = ['empresa_id', 'habilitada', 'empresa_api', 'api_key', 'establecimiento', 'punto', 'formato_kude'];

    protected $hidden = ['api_key'];

    protected $casts = [
        'habilitada' => 'boolean',
        'api_key'    => 'encrypted',
    ];

    public static function de(?Empresa $empresa): ?self
    {
        return $empresa ? self::where('empresa_id', $empresa->id)->first() : null;
    }

    /** Lista para emitir: activada y con empresa y clave cargadas. */
    public function lista(): bool
    {
        return $this->habilitada && trim((string) $this->empresa_api) !== '' && trim((string) $this->api_key) !== '';
    }
}
