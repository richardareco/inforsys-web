<?php

namespace App\Filament\Resources\ItemResource\Pages;

use App\Filament\Resources\ItemResource;
use App\Services\Productos\FotosProducto;
use Filament\Notifications\Notification;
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
                ->after(fn ($record) => $this->guardarFotos($record->item)),
        ];
    }

    /** Guarda en itemsimage las fotos elegidas en la ventana de Crear o Editar y avisa cómo salió. */
    public function guardarFotos(string $item): void
    {
        if (!$this->fotosNuevas) {
            return;
        }
        $r = app(FotosProducto::class)->agregar($item, $this->fotosNuevas);
        $this->fotosNuevas = [];

        if ($r['omitidas'] > 0) {
            Notification::make()->title('Algunas fotos no se agregaron')
                ->body('Cada producto admite hasta ' . FotosProducto::MAXIMO . ' fotos. Eliminá alguna para subir otras.')->warning()->send();
        }
        if ($r['invalidas'] > 0) {
            Notification::make()->title('Hay archivos que no son imágenes válidas')->warning()->send();
        }
    }

    /**
     * Botón de eliminar de cada foto en la ventana de Editar (vista filament.resources.item-fotos): borra en el momento,
     * sin guardar el formulario. Solo fotos del producto que está abierto.
     */
    public function eliminarFoto(int $nro): void
    {
        $record = $this->getMountedTableActionRecord();
        if (!$record) {
            return;
        }
        $ok = app(FotosProducto::class)->eliminar($record->item, $nro);

        Notification::make()
            ->title($ok ? 'Foto eliminada' : 'No se encontró la foto')
            ->{$ok ? 'success' : 'warning'}()
            ->send();
    }
}
