<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Días de validez de los presupuestos (sale en el PDF y en el mensaje de WhatsApp). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empresas', function (Blueprint $t) {
            $t->unsignedSmallInteger('presupuesto_validez')->default(15)->after('venta_por_medida');
        });
    }

    public function down(): void
    {
        Schema::table('empresas', fn (Blueprint $t) => $t->dropColumn('presupuesto_validez'));
    }
};
