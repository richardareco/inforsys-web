<?php

namespace App\Filament\Resources\ClienteResource\Pages;

use App\Filament\Resources\ClienteResource;
use App\Services\Terceros\DatoInvalido;
use App\Services\Terceros\RegistroCliente;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class EditCliente extends EditRecord
{
    protected static string $resource = ClienteResource::class;

    public function getTitle(): string | Htmlable
    {
        return trim((string) $this->record->custname) ?: 'Cliente';
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return (new RegistroCliente)->formulario($this->record);
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            return (new RegistroCliente)->guardar($data, $record, Auth::user());
        } catch (DatoInvalido $e) {
            throw ValidationException::withMessages(['data.' . $e->campo => $e->getMessage()]);
        }
    }

    protected function getSavedNotificationTitle(): ?string
    {
        return 'Cliente guardado';
    }

    protected function getRedirectUrl(): ?string
    {
        return $this->getResource()::getUrl('index');
    }

    protected function getHeaderActions(): array
    {
        return [ClienteResource::accionEliminar(Actions\DeleteAction::class)];
    }
}
