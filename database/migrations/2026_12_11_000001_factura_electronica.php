<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Facturación electrónica con la API de InforSys (factura.inforsyspdv.com):
 * - factura_config: datos de conexión de cada empresa (la API key va cifrada).
 * - facturas_electronicas: cada factura enviada desde la web, con el JSON exacto (para reintentar sin cambiar nada) y su estado.
 * - Módulo "facturacion" (Ventas → Facturas electrónicas) para los administradores.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('factura_config', function (Blueprint $t) {
            $t->id();
            $t->foreignId('empresa_id')->unique()->constrained('empresas')->cascadeOnDelete();
            $t->boolean('habilitada')->default(false);
            $t->string('empresa_api', 60)->nullable();
            $t->text('api_key')->nullable();
            $t->string('establecimiento', 3)->default('001');
            $t->string('punto', 3)->default('001');
            $t->string('formato_kude', 5)->default('80mm');
            $t->timestamps();
        });

        Schema::create('facturas_electronicas', function (Blueprint $t) {
            $t->id();
            $t->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $t->string('invnr', 20);
            $t->string('numero', 15)->nullable();          // 001-001-0000123
            $t->string('cdc', 44)->nullable();
            $t->string('estado', 30);                      // ver FacturaElectronica::ESTADOS
            $t->longText('payload')->nullable();
            $t->string('custnr', 20)->nullable();
            $t->string('cliente', 100)->nullable();
            $t->string('ruc', 20)->nullable();
            $t->decimal('total', 15, 0)->default(0);
            $t->string('respuesta_codigo', 20)->nullable();
            $t->string('respuesta_mensaje', 500)->nullable();
            $t->unsignedSmallInteger('intentos')->default(0);
            $t->timestamp('enviada_at')->nullable();
            $t->timestamp('aprobada_at')->nullable();
            $t->timestamp('consultada_at')->nullable();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['empresa_id', 'invnr']);
            $t->unique(['empresa_id', 'numero']);
            $t->index(['empresa_id', 'estado']);
        });

        User::query()->where('role', 'administrador')->each(function (User $u) {
            $a = (array) ($u->accesos ?? []);
            $a['facturacion'] = true;
            $u->forceFill(['accesos' => $a])->saveQuietly();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('facturas_electronicas');
        Schema::dropIfExists('factura_config');
    }
};
