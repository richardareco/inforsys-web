<?php

namespace App\Filament\Resources\TiendaPedidoResource\Pages;

use App\Filament\Resources\TiendaPedidoResource;
use Filament\Resources\Components\Tab;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;

class ListTiendaPedidos extends ListRecords
{
    protected static string $resource = TiendaPedidoResource::class;

    public function getTitle(): string | Htmlable
    {
        return 'Pedidos de la tienda';
    }

    public function getSubheading(): string | Htmlable | null
    {
        return 'Pedidos que hacen tus clientes desde la tienda online. Revisalos y generá la venta: recién ahí se descuenta el stock.';
    }

    public function getBreadcrumbs(): array
    {
        return [];
    }

    public function getTabs(): array
    {
        $cuenta = fn (array $estados) => TiendaPedidoResource::getEloquentQuery()->whereIn('estado', $estados)->count();

        return [
            'pendiente' => Tab::make('Pendientes')->badge($cuenta(['pendiente', 'procesando']) ?: null)->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('estado', ['pendiente', 'procesando'])),
            'vendido' => Tab::make('Vendidos')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('estado', 'vendido')),
            'anulado' => Tab::make('Anulados')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('estado', 'anulado')),
            'todos' => Tab::make('Todos'),
        ];
    }
}
