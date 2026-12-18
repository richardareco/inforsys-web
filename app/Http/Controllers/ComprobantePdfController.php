<?php

namespace App\Http\Controllers;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;

class ComprobantePdfController extends Controller
{
    public function cierreCaja(Request $request)
    {
        abort_unless(\App\Filament\Pages\CierreCajaPage::canAccess(), 403);

        $fecha = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query('fecha'))
            ? $request->query('fecha')
            : today()->toDateString();

        return view('filament.components.cierre-caja-print', [
            'd'        => \App\Filament\Pages\CierreCajaPage::datos($fecha),
            'fecha'    => $fecha,
            'empresa'  => Auth::user()->empresa,
            'usuario'  => Auth::user(),
            'generado' => now()->locale('es')->isoFormat('DD/MM/YYYY [a las] HH:mm'),
        ]);
    }

    public function ticket(Request $request, $invnr)
    {
        $factura = DB::connection('delphi')->table('invo1')->where('invnr', $invnr)->first();
        abort_if(!$factura, 404, 'Factura no encontrada');

        $detalles = DB::connection('delphi')->table('invo2')->where('invnr', $invnr)->get();
        $cliente  = DB::connection('delphi')->table('cliente')->where('custnr', $factura->custnr)->first();
        $cajero   = DB::connection('delphi')->table('personal')->where('pernr', $factura->pernr)->first();

        $medio = $request->query('medio');
        if (!in_array($medio, ['efectivo', 'transferencia', 'tarjeta', 'qr', 'credito', 'pendiente'], true)) {
            $medio = $this->medioDePago($factura);
        }
        $pago = is_numeric($request->query('pago')) ? (float) $request->query('pago') : null;

        return view('filament.components.ticket-print', [
            'pagos'    => $this->pagosDeCaja($factura),
            'empresa'  => Auth::user()->empresa,
            'factura'  => $factura,
            'detalles' => $detalles,
            'cliente'  => $cliente,
            'cajero'   => $cajero,
            'invnr'    => $invnr,
            'medio'    => $medio,
            'pago'     => $pago,
            'reimpresion' => $request->boolean('reimpresion'),
        ]);
    }

    /** Alto en puntos del PDF tipo ticket: cabecera y pie fijos + cada renglón (las descripciones largas ocupan dos). */
    private function altoTicket(int $renglones, bool $conLogo, int $formasPago): float
    {
        return 285 + ($conLogo ? 70 : 0) + $renglones * 24 + max(0, $formasPago - 1) * 14;
    }

    /**
     * Importe cobrado con cada forma de pago según el movimiento de caja de la venta (solo las usadas).
     *
     * @return array<string, float>
     */
    private function pagosDeCaja(object $factura): array
    {
        if (trim((string) ($factura->cajanr ?? '')) === '') {
            return [];
        }

        $caja = DB::connection('delphi')->table('cajareg')->where('cajanr', $factura->cajanr)->first();
        if (!$caja) {
            return [];
        }
        $caja = (object) array_change_key_case((array) $caja, CASE_LOWER);

        return array_filter([
            'efectivo'      => (float) ($caja->paygs ?? 0),
            'transferencia' => (float) ($caja->paytr ?? 0),
            'tarjeta'       => (float) ($caja->paytj ?? 0),
            'otros'         => (float) ($caja->paycq ?? 0) + (float) ($caja->payot ?? 0),
        ], fn ($v) => $v > 0);
    }

    /** Deduce la forma de pago de una venta a partir de su registro en caja. */
    private function medioDePago(object $factura): string
    {
        if ((float) ($factura->acredito ?? 0) > 0) {
            return 'credito';
        }

        $caja = $factura->cajanr
            ? DB::connection('delphi')->table('cajareg')->where('cajanr', $factura->cajanr)->first()
            : null;

        // Sin módulo de caja las ventas no pasan por caja: quedan pendientes de cobro (no son "efectivo")
        if (!$caja && !(Auth::user()?->empresa?->modulo_caja_enabled ?? true)) {
            return 'pendiente';
        }

        if ($caja) {
            $caja = (object) array_change_key_case((array) $caja, CASE_LOWER);
            if ((float) $caja->paytr > 0) return 'transferencia';
            if ((float) $caja->paytj > 0) return 'tarjeta';
        }

        return 'efectivo';
    }

    public function generarComprobante($invnr)
    {
        $user = Auth::user();
        $empresa = $user->empresa;

        // Obtener cabecera de factura
        $factura = DB::connection('delphi')
            ->table('invo1')
            ->where('invnr', $invnr)
            ->first();

        if (!$factura) {
            return response()->json(['error' => 'Factura no encontrada'], 404);
        }

        // Obtener detalles de factura
        $detalles = DB::connection('delphi')
            ->table('invo2')
            ->where('invnr', $invnr)
            ->get();

        // Obtener datos del cliente
        $cliente = DB::connection('delphi')
            ->table('cliente')
            ->where('custnr', $factura->custnr)
            ->first();

        // Vendedor / cajero de la venta (invo1.pernr = personal.pernr)
        $cajero = DB::connection('delphi')->table('personal')->where('pernr', $factura->pernr)->first();

        $logoPath = null;
        if ($empresa?->logo && is_file($p = storage_path('app/public/' . $empresa->logo))) {
            $logoPath = $p;
        }

        $data = [
            'empresa'  => $empresa,
            'factura'  => $factura,
            'detalles' => $detalles,
            'cliente'  => $cliente,
            'cajero'   => $cajero,
            'invnr'    => $invnr,
            'logoPath' => $logoPath,
            'medio'    => $this->medioDePago($factura),
            'pagos'    => $this->pagosDeCaja($factura),
        ];

        $pdf = Pdf::loadView('filament.components.comprobante-pdf', $data)
            // Hoja del tamaño de un ticket (80 mm de ancho) con el alto según los renglones: en el celular se lee
            // entero, sin una hoja A4 casi en blanco alrededor
            ->setPaper([0, 0, 240, $this->altoTicket(count($detalles), $logoPath !== null, count($data['pagos']))]);

        return $pdf->stream("comprobante-{$invnr}.pdf");
    }
}
