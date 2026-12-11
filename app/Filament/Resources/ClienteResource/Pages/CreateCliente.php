<?php

namespace App\Filament\Resources\ClienteResource\Pages;

use App\Filament\Resources\ClienteResource;
use App\Services\Terceros\DatoInvalido;
use App\Services\Terceros\RegistroCliente;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class CreateCliente extends CreateRecord
{
    protected static string $resource = ClienteResource::class;

    protected static bool $canCreateAnother = false;

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return (new RegistroCliente)->guardar($data, null, Auth::user());
        } catch (DatoInvalido $e) {
            throw ValidationException::withMessages(['data.' . $e->campo => $e->getMessage()]);
        }
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'Cliente registrado con el código ' . $this->record->custnr;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
