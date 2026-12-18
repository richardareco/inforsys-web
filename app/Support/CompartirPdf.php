<?php

namespace App\Support;

use App\Services\Ventas\RegistroPresupuesto;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Js;

/**
 * Acción "Compartir PDF" para tablas y páginas de Filament: el clic corre en el navegador (window.compartirPdf, ver
 * filament/components/compartir-pdf-script) y comparte el PDF como archivo (WhatsApp, correo…). $config recibe el
 * registro y devuelve [url, nombre, titulo, texto, telefono]; null oculta la acción.
 */
class CompartirPdf
{
    /** @param class-string $clase Filament\Actions\Action o Filament\Tables\Actions\Action */
    public static function accion(string $clase, Closure $config, string $nombre = 'compartir')
    {
        return $clase::make($nombre)
            ->label('Compartir PDF')
            ->icon('heroicon-m-share')
            ->color('primary')
            ->visible(fn ($record = null) => $config($record) !== null)
            ->alpineClickHandler(fn ($record = null) => 'window.compartirPdf(' . Js::from(self::cfg($config($record) ?? [])) . ')');
    }

    /** Configuración para el navegador: agrega el enlace de WhatsApp de respaldo (PC sin compartir archivos). */
    public static function cfg(array $c): array
    {
        $tel = RegistroPresupuesto::telefonoWhatsapp($c['telefono'] ?? null);

        return [
            'url'      => $c['url'],
            'nombre'   => $c['nombre'],
            'titulo'   => $c['titulo'] ?? $c['nombre'],
            'texto'    => $c['texto'] ?? '',
            // Sin compartir archivos se abre WhatsApp con este texto (puede ser más largo que el del menú)
            'whatsapp' => 'https://wa.me/' . ($tel ?? '') . '?text=' . rawurlencode($c['whatsapp_texto'] ?? $c['texto'] ?? ''),
        ];
    }

    /** Celular (o teléfono) de un cliente de Delphi, el primero que parezca un número. */
    public static function telefonoCliente(?string $custnr): ?string
    {
        if (!$custnr) {
            return null;
        }

        // Una consulta por cliente aunque la tabla lo pida varias veces (once() se limpia en cada pedido)
        return once(function () use ($custnr) {
            $c = DB::connection('delphi')->table('cliente')->where('custnr', $custnr)->first(['celular1', 'telef1']);

            return collect([$c->celular1 ?? null, $c->telef1 ?? null])
                ->first(fn ($t) => RegistroPresupuesto::telefonoWhatsapp($t) !== null);
        });
    }

    public static function gs($n): string
    {
        return 'Gs. ' . number_format((float) $n, 0, ',', '.');
    }
}
