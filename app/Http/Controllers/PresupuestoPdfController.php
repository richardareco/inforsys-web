<?php

namespace App\Http\Controllers;

use App\Services\Ventas\RegistroPresupuesto;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** PDF del presupuesto: se abre en el navegador (?download=1 lo descarga). */
class PresupuestoPdfController extends Controller
{
    public function export(Request $request, string $presnr)
    {
        abort_unless(\App\Support\Modulos::permite(Auth::user(), 'presupuestos'), 403);

        $datos = (new RegistroPresupuesto)->leer($presnr);
        abort_if(!$datos, 404);
        $presupuesto = $datos['cabecera'];

        // Un vendedor solo ve sus presupuestos
        $user = Auth::user();
        abort_if($user->role === 'vendedor' && $user->personal_id && (string) $presupuesto->pernr !== (string) $user->personal_id, 403);

        $db       = DB::connection('delphi');
        $cliente  = $db->table('cliente')->where('custnr', $presupuesto->custnr)->first();
        $vendedor = $presupuesto->pernr ? $db->table('personal')->where('pernr', $presupuesto->pernr)->value('pername') : null;
        $items    = $datos['lineas'];
        $empresa  = $user->empresa;
        $estado   = RegistroPresupuesto::estado($presupuesto);
        $validoHasta = RegistroPresupuesto::validoHasta($presupuesto, $empresa);
        $diasValidez = max(1, (int) ($empresa?->presupuesto_validez ?? 15));

        $logoPath = null;
        if ($empresa?->logo && file_exists($path = storage_path('app/public/' . $empresa->logo))) {
            $logoPath = $path;
        }

        $pdf = Pdf::loadView('pdf.presupuesto', compact(
            'presupuesto', 'cliente', 'items', 'empresa', 'logoPath', 'vendedor', 'estado', 'validoHasta', 'diasValidez'
        ))->setPaper('a4', 'portrait');

        $archivo = "presupuesto-{$presnr}.pdf";

        return $request->boolean('download') ? $pdf->download($archivo) : $pdf->stream($archivo);
    }
}
