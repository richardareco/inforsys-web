<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Configuración de la empresa "Pedir cantidad y precio (venta por metro)": el POS abre una ventana de cantidad y precio
 * en cada producto, y los productos con unidad Metro se venden por caja cerrada (items.pack = metros por caja).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empresas', function (Blueprint $t) {
            $t->boolean('venta_por_medida')->default(false)->after('permitir_venta_sin_stock');
        });
    }

    public function down(): void
    {
        Schema::table('empresas', fn (Blueprint $t) => $t->dropColumn('venta_por_medida'));
    }
};
