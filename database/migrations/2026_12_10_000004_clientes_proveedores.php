<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * - empresas.consulta_ruc: completar el nombre del cliente o proveedor consultando su RUC (turuc.com.py). Apagado por defecto.
 * - Módulo Proveedores: lo reciben los administradores y quien ya tenía Compras.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('empresas', 'consulta_ruc')) {
            Schema::table('empresas', fn (Blueprint $t) => $t->boolean('consulta_ruc')->default(false));
        }

        User::query()->each(function (User $u) {
            $a = (array) ($u->accesos ?? []);
            if ($u->role === 'administrador' || !empty($a['compras'])) {
                $a['proveedores'] = true;
                $u->forceFill(['accesos' => $a])->saveQuietly();
            }
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('empresas', 'consulta_ruc')) {
            Schema::table('empresas', fn (Blueprint $t) => $t->dropColumn('consulta_ruc'));
        }
    }
};
