<?php

namespace App\Http\Controllers;

use App\Models\FacturaElectronica;
use App\Services\Facturacion\ApiFacturaError;
use App\Services\Facturacion\EmisionFactura;
use Illuminate\Http\Request;

/** PDF (KuDE) de una factura electrónica: lo pide el servidor a la API para que la API key no llegue al navegador. */
class FacturaKudeController extends Controller
{
    public function show(Request $request, FacturaElectronica $factura)
    {
        $user = $request->user();
        abort_unless($user && ($user->isSuperAdmin() || (int) $user->empresa_id === (int) $factura->empresa_id), 404);
        abort_unless($factura->cdc, 404);

        $formato = in_array($request->query('formato'), ['a4', '80mm'], true) ? $request->query('formato') : null;
        try {
            $pdf = EmisionFactura::para($factura->empresa)->kude($factura, $formato);
        } catch (ApiFacturaError $e) {
            return response('No se pudo obtener la factura: ' . e($e->getMessage()), 502)->header('Content-Type', 'text/plain; charset=utf-8');
        }

        return response($pdf, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="factura-' . $factura->numero . '.pdf"',
            'Cache-Control'       => 'private, no-store',
        ]);
    }
}
