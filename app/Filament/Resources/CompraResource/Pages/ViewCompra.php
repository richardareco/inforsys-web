<?php

namespace App\Filament\Resources\CompraResource\Pages;

use App\Filament\Pages\NuevaCompraPage;
use App\Filament\Resources\CompraResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;

class ViewCompra extends ViewRecord
{
    protected static string $resource = CompraResource::class;

    public function getTitle(): string | Htmlable
    {
        return 'Compra ' . $this->record->compnr;
    }

    protected function getHeaderActions(): array
    {
        return [
            CompraResource::accionAnular(Action::class)->after(fn () => $this->record->refresh()),
            Action::make('nueva')->label('Nueva compra')->icon('heroicon-o-plus')->color('gray')->url(NuevaCompraPage::getUrl()),
            Action::make('volver')->label('Volver')->icon('heroicon-o-arrow-left')->color('gray')->url(CompraResource::getUrl('index')),
        ];
    }
}
