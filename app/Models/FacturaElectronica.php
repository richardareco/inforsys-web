<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Factura electrónica emitida desde la web (la venta está en invo1 de Delphi). */
class FacturaElectronica extends Model
{
    protected $table = 'facturas_electronicas';

    protected $guarded = [];

    protected $casts = [
        'total'         => 'float',
        'enviada_at'    => 'datetime',
        'aprobada_at'   => 'datetime',
        'consultada_at' => 'datetime',
    ];

    /** Estados propios + los de SIFEN que devuelve /de/estado. */
    public const ESTADOS = [
        'PENDIENTE'                 => ['Preparando', 'gray'],
        'SIN_CONFIRMAR'             => ['Sin confirmar (se reintenta)', 'warning'],
        'ERROR'                     => ['No enviada', 'danger'],
        'RECEIVED'                  => ['Enviada, esperando a SIFEN', 'info'],
        'PROCESSING'                => ['SIFEN la está procesando', 'info'],
        'APPROVED'                  => ['Aprobada', 'success'],
        'APPROVED_WITH_OBSERVATION' => ['Aprobada con observación', 'success'],
        'REJECTED'                  => ['Rechazada por SIFEN', 'danger'],
        'NOT_QUEUED'                => ['SIFEN no la encoló', 'danger'],
        'UNKNOWN'                   => ['Resultado incierto', 'warning'],
        'REVIEW_REQUIRED'           => ['Revisar con soporte', 'warning'],
    ];

    /** Estados en los que hay que seguir consultando a la API. */
    public const EN_CURSO = ['RECEIVED', 'PROCESSING', 'UNKNOWN', 'SIGNED'];

    public function etiqueta(): string
    {
        return self::ESTADOS[$this->estado][0] ?? $this->estado;
    }

    public function color(): string
    {
        return self::ESTADOS[$this->estado][1] ?? 'gray';
    }

    public function aprobada(): bool
    {
        return in_array($this->estado, ['APPROVED', 'APPROVED_WITH_OBSERVATION'], true);
    }

    public function empresa()
    {
        return $this->belongsTo(Empresa::class);
    }
}
