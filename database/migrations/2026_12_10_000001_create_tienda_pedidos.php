<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pedidos que el cliente hace desde el carrito de la tienda online (modo "Generar pedido en el sistema").
 * Viven en la base de la web: no tocan la base Delphi ni el stock hasta que el vendedor genera la venta.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ecom_config', function (Blueprint $table) {
            // whatsapp = el carrito arma un mensaje de WhatsApp | pedido = el pedido queda registrado en el sistema
            $table->string('modo_carrito', 20)->default('whatsapp')->after('carrito_activo');
        });

        Schema::create('tienda_pedidos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->unsignedInteger('numero');                  // correlativo por empresa: WEB-00001
            $table->string('token', 40)->unique();              // enlace privado de seguimiento del cliente
            $table->string('estado', 20)->default('pendiente'); // pendiente | procesando | vendido | anulado
            $table->string('nombre_cliente', 100);
            $table->string('telefono', 30);
            $table->string('ruc', 20)->nullable();
            $table->string('entrega_tipo', 10)->default('retiro'); // retiro | envio
            $table->string('direccion_entrega', 200)->nullable();
            $table->string('forma_pago', 20)->default('efectivo');
            $table->string('observacion', 300)->nullable();
            $table->decimal('total', 14, 2)->default(0);
            $table->string('venta_invnr', 20)->nullable();
            $table->string('cliente_delphi', 20)->nullable();
            $table->boolean('cobrado')->default(false);         // la venta se cobró en caja al generarla
            $table->string('forma_cobro', 20)->nullable();
            $table->timestamp('vendido_at')->nullable();
            $table->timestamp('anulado_at')->nullable();
            $table->string('motivo_anulacion', 200)->nullable();
            $table->foreignId('gestionado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['empresa_id', 'numero']);
            $table->index(['empresa_id', 'estado']);
        });

        Schema::create('tienda_pedido_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pedido_id')->constrained('tienda_pedidos')->cascadeOnDelete();
            $table->string('item', 30);
            $table->string('descr', 120);
            $table->decimal('cantidad', 12, 3);
            $table->decimal('precio', 14, 2);
            $table->decimal('subtotal', 14, 2);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tienda_pedido_items');
        Schema::dropIfExists('tienda_pedidos');
        Schema::table('ecom_config', fn (Blueprint $t) => $t->dropColumn('modo_carrito'));
    }
};
