<?php

namespace App\Console\Commands;

use App\Models\Empresa;
use App\Models\FacturaConfig;
use App\Services\Facturacion\EmisionFactura;
use Illuminate\Console\Command;

/** Consulta en la API el estado de las facturas electrónicas en curso y reintenta las que quedaron sin confirmar. */
class FacturasEstado extends Command
{
    protected $signature = 'facturas:estado {--empresa= : solo esta empresa (id)}';
    protected $description = 'Actualiza el estado SIFEN de las facturas electrónicas enviadas desde la web';

    public function handle(): int
    {
        $ids = FacturaConfig::where('habilitada', true)->when($this->option('empresa'), fn ($q, $e) => $q->where('empresa_id', $e))->pluck('empresa_id');

        foreach (Empresa::whereIn('id', $ids)->get() as $empresa) {
            try {
                EmisionFactura::conectar($empresa);
                $n = (new EmisionFactura($empresa))->actualizarEstados();
                if ($n) {
                    $this->info("{$empresa->nombre}: {$n} factura(s) cambiaron de estado");
                }
            } catch (\Throwable $e) {
                report($e);
                $this->error("{$empresa->nombre}: {$e->getMessage()}");
            }
        }

        return self::SUCCESS;
    }
}
