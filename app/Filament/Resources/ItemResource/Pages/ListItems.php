<?php

namespace App\Filament\Resources\ItemResource\Pages;

use App\Filament\Resources\ItemResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\MaxWidth;

class ListItems extends ListRecords
{
    protected static string $resource = ItemResource::class;

    /** Fotos elegidas en la ventana de Crear: se guardan cuando el producto ya tiene su código. */
    public array $fotosNuevas = [];

    /** La tabla es ancha (precios, costo, stock): usa todo el ancho para que no se esconda la columna de acciones. */
    public function getMaxContentWidth(): MaxWidth|string|null
    {
        return MaxWidth::Full;
    }

    protected function getHeaderActions(): array
    {
        return [
            \Filament\Actions\CreateAction::make()
                ->label('Crear Producto')
                // El formulario se abre en una ventana: el código se genera acá (el campo está deshabilitado)
                // y las fotos van a itemsimage después de crear el producto
                ->mutateFormDataUsing(function (array $data): array {
                    $data['item'] = ItemResource::siguienteCodigo();
                    $this->fotosNuevas = array_values($data['fotos_nuevas'] ?? []);
                    unset($data['fotos_nuevas'], $data['image'], $data['fotos_actuales']);

                    return $data;
                })
                ->after(function ($record) {
                    if ($this->fotosNuevas) {
                        app(\App\Services\Productos\FotosProducto::class)->agregar($record->item, $this->fotosNuevas);
                        $this->fotosNuevas = [];
                    }
                }),
        ];
    }
}
