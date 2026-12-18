<?php

namespace App\Filament\Resources\HistorialVentasResource\Pages;

use App\Filament\Resources\HistorialVentasResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;

class ViewHistorialVenta extends ViewRecord
{
    protected static string $resource = HistorialVentasResource::class;

    /** Deja el PDF listo para que "Compartir PDF" abra el menú en el mismo toque. */
    public function getFooter(): ?\Illuminate\Contracts\View\View
    {
        $c = HistorialVentasResource::compartir($this->record);

        return $c ? view('filament.components.precargar-pdf', ['url' => $c['url'], 'nombre' => $c['nombre']]) : null;
    }

    protected function getHeaderActions(): array
    {
        return [
            \Filament\Actions\Action::make('imprimir')
                ->label('Imprimir ticket')
                ->icon('heroicon-o-printer')
                ->color('primary')
                ->url(fn () => url('/comprobante/' . $this->record->invnr . '/ticket') . '?reimpresion=1')
                ->openUrlInNewTab(),
            \App\Support\CompartirPdf::accion(Action::class, fn () => HistorialVentasResource::compartir($this->record)),
            \Filament\Actions\Action::make('volver')
                ->label('Volver al listado')
                ->icon('heroicon-o-arrow-left')
                ->color('gray')
                ->url(HistorialVentasResource::getUrl('index')),
        ];
    }
}
