<?php

namespace App\Filament\Resources\TiendaPedidoResource\Pages;

use App\Filament\Resources\TiendaPedidoResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;

class ViewTiendaPedido extends ViewRecord
{
    protected static string $resource = TiendaPedidoResource::class;

    public function getTitle(): string | Htmlable
    {
        return 'Pedido ' . $this->record->codigo;
    }

    protected function getHeaderActions(): array
    {
        return [
            TiendaPedidoResource::accionGenerar(Action::class)->after(fn () => $this->record->refresh()),
            TiendaPedidoResource::accionTicket(Action::class),
            TiendaPedidoResource::accionWhatsApp(Action::class),
            TiendaPedidoResource::accionAnular(Action::class)->after(fn () => $this->record->refresh()),
            Action::make('volver')->label('Volver')->icon('heroicon-o-arrow-left')->color('gray')
                ->url(TiendaPedidoResource::getUrl('index')),
        ];
    }
}
