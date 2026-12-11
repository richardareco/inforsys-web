<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;

/** Ventas → Pedidos de la tienda: lo reciben los administradores y los vendedores que ya existen. */
return new class extends Migration
{
    public function up(): void
    {
        User::query()->whereIn('role', ['administrador', 'vendedor'])->each(function (User $u) {
            $a = (array) ($u->accesos ?? []);
            $a['pedidos_tienda'] = true;
            $u->forceFill(['accesos' => $a])->saveQuietly();
        });
    }

    public function down(): void
    {
        // El acceso es inofensivo: no se revierte
    }
};
