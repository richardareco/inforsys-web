<?php

namespace App\Filament\Resources\ProveedorResource\Pages;

use App\Filament\Resources\ProveedorResource;
use App\Services\Terceros\DatoInvalido;
use App\Services\Terceros\RegistroProveedor;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class EditProveedor extends EditRecord
{
    protected static string $resource = ProveedorResource::class;

    public function getTitle(): string | Htmlable
    {
        return trim((string) $this->record->suppname) ?: 'Proveedor';
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return (new RegistroProveedor)->formulario($this->record);
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            return (new RegistroProveedor)->guardar($data, $record, Auth::user());
        } catch (DatoInvalido $e) {
            throw ValidationException::withMessages(['data.' . $e->campo => $e->getMessage()]);
        }
    }

    protected function getSavedNotificationTitle(): ?string
    {
        return 'Proveedor guardado';
    }

    protected function getRedirectUrl(): ?string
    {
        return $this->getResource()::getUrl('index');
    }

    protected function getHeaderActions(): array
    {
        return [ProveedorResource::accionEliminar(Actions\DeleteAction::class)];
    }
}
