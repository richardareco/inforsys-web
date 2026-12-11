<?php

namespace App\Filament\Resources\CompraResource\Pages;

use App\Filament\Pages\NuevaCompraPage;
use App\Filament\Resources\CompraResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;

class ListCompras extends ListRecords
{
    protected static string $resource = CompraResource::class;

    public function getBreadcrumbs(): array
    {
        return [];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('nueva')->label('Nueva compra')->icon('heroicon-o-plus')->url(NuevaCompraPage::getUrl()),
        ];
    }
}
