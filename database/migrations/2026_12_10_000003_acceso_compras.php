<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;

/** Módulo Compras: lo reciben los administradores que ya existen. */
return new class extends Migration
{
    public function up(): void
    {
        User::query()->where('role', 'administrador')->each(function (User $u) {
            $a = (array) ($u->accesos ?? []);
            $a['compras'] = true;
            $u->forceFill(['accesos' => $a])->saveQuietly();
        });
    }

    public function down(): void
    {
        // El acceso es inofensivo: no se revierte
    }
};
