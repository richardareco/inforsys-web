<?php

namespace App\Filament\Resources\ProveedorResource\Pages;

use App\Filament\Resources\ProveedorResource;
use App\Services\Terceros\DatoInvalido;
use App\Services\Terceros\RegistroProveedor;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class CreateProveedor extends CreateRecord
{
    protected static string $resource = ProveedorResource::class;

    protected static bool $canCreateAnother = false;

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return (new RegistroProveedor)->guardar($data, null, Auth::user());
        } catch (DatoInvalido $e) {
            throw ValidationException::withMessages(['data.' . $e->campo => $e->getMessage()]);
        }
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'Proveedor registrado con el código ' . $this->record->suppnr;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
