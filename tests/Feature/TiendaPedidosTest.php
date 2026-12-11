<?php

namespace Tests\Feature;

use App\Filament\Resources\TiendaPedidoResource;
use App\Filament\Resources\TiendaPedidoResource\Pages\ListTiendaPedidos;
use App\Models\EcomConfig;
use App\Models\TiendaPedido;
use App\Models\User;
use App\Models\WaContacto;
use App\Models\WaPedido;
use App\Services\Caja\CobrosPendientes;
use App\Services\Tienda\PedidosTienda;
use App\Services\WhatsApp\ReglaDeNegocio;
use App\Services\WhatsApp\VentaDelphiService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Tests\Concerns\BaseDelphiSqlite;
use Tests\TestCase;

/**
 * Tienda online en modo "Generar pedido": el cliente hace el pedido desde el carrito (queda pendiente, sin tocar
 * Delphi ni el stock) y el vendedor genera la venta (con caja: cobrada; sin caja: pendiente para Caja → Cobros).
 */
class TiendaPedidosTest extends TestCase
{
    use BaseDelphiSqlite, RefreshDatabase;

    private EcomConfig $tienda;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-10 11:00:00'));
        $this->prepararDelphi();
        $this->prepararEmpresa(['modulo_caja_enabled' => false, 'db_name' => config('database.connections.delphi.database')], ['pedidos_tienda' => true]);
        $this->tienda = EcomConfig::create([
            'empresa_id' => $this->empresa->id, 'activo' => true, 'slug' => 'boutique', 'nombre' => 'Boutique',
            'carrito_activo' => true, 'modo_carrito' => 'pedido', 'mostrar_precios' => true,
        ]);
        $this->producto('A1', ['descr' => 'BASE FLUIDA', 'precio3' => 50000, 'precio1' => 40000, 'costo' => 20000], 10);
        $this->producto('B2', ['descr' => 'LABIAL ROJO', 'precio3' => 25000, 'costo' => 9000], 5);
        RateLimiter::clear('m127.0.0.1');
        RateLimiter::clear('h127.0.0.1');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function datos(array $extra = []): array
    {
        return array_merge([
            'nombre' => 'Ana Benítez', 'telefono' => '0981 123 456', 'entrega_tipo' => 'retiro', 'forma_pago' => 'transferencia',
            'ruc' => '', 'observacion' => 'Paso a la tarde', 'items' => [['c' => 'A1', 'q' => 2], ['c' => 'B2', 'q' => 1]],
        ], $extra);
    }

    private function enviar(array $extra = [], array $headers = [])
    {
        auth()->logout();   // la tienda es pública

        return $this->postJson('/tienda/boutique/pedido', $this->datos($extra), $headers);
    }

    private function stock(string $item): float
    {
        return (float) DB::connection('delphi')->table('itemsdepo')->where('item', $item)->value('qty');
    }

    private function pedido(array $extra = []): TiendaPedido
    {
        $this->enviar($extra)->assertOk();
        $this->actingAs($this->usuario);

        return TiendaPedido::latest('id')->firstOrFail();
    }

    // ───────────── Pedido del cliente (público) ─────────────

    public function test_el_pedido_queda_pendiente_sin_tocar_delphi_ni_el_stock(): void
    {
        $r = $this->enviar()->assertOk()->assertJson(['ok' => true, 'codigo' => 'WEB-00001']);

        $p = TiendaPedido::with('items')->firstOrFail();
        $this->assertSame('pendiente', $p->estado);
        $this->assertSame($this->empresa->id, $p->empresa_id);
        $this->assertSame(['Ana Benítez', '595981123456', 'retiro', 'transferencia', 'Paso a la tarde'], [$p->nombre_cliente, $p->telefono, $p->entrega_tipo, $p->forma_pago, $p->observacion]);
        $this->assertSame(125000.0, $p->total);
        $this->assertSame([['A1', 'BASE FLUIDA', 2.0, 50000.0, 100000.0], ['B2', 'LABIAL ROJO', 1.0, 25000.0, 25000.0]],
            $p->items->map(fn ($i) => [$i->item, $i->descr, $i->cantidad, $i->precio, $i->subtotal])->all());
        $this->assertStringEndsWith('/tienda/boutique/pedido/' . $p->token, $r->json('url'));

        $this->assertSame(0, DB::connection('delphi')->table('invo1')->count());
        $this->assertSame([10.0, 5.0], [$this->stock('A1'), $this->stock('B2')]);
    }

    public function test_los_precios_salen_del_sistema_aunque_la_tienda_no_los_muestre(): void
    {
        $this->tienda->update(['mostrar_precios' => false]);

        $this->enviar(['items' => [['c' => 'A1', 'q' => 1, 'p' => 1]]])->assertOk();

        $this->assertSame(50000.0, TiendaPedido::firstOrFail()->total);
    }

    public function test_aplica_el_precio_mayorista_desde_la_cantidad_configurada(): void
    {
        $this->tienda->update(['mostrar_mayorista' => true, 'mayorista_min_unidades' => 3]);

        $this->enviar(['items' => [['c' => 'A1', 'q' => 3], ['c' => 'B2', 'q' => 3]]])->assertOk();

        $p = TiendaPedido::with('items')->firstOrFail();
        $this->assertSame([40000.0, 25000.0], $p->items->pluck('precio')->all());   // B2 no tiene precio mayorista
        $this->assertSame(195000.0, $p->total);
    }

    public function test_los_numeros_son_correlativos_por_empresa(): void
    {
        $this->enviar()->assertJson(['codigo' => 'WEB-00001']);
        $this->enviar()->assertJson(['codigo' => 'WEB-00002']);
    }

    public function test_en_modo_whatsapp_la_tienda_no_recibe_pedidos(): void
    {
        $this->tienda->update(['modo_carrito' => 'whatsapp', 'whatsapp' => '0981 000111']);

        $this->enviar()->assertNotFound();
        $this->assertSame(0, TiendaPedido::count());
    }

    public function test_valida_los_datos_del_cliente(): void
    {
        $this->enviar(['nombre' => ''])->assertStatus(422)->assertJson(['error' => 'Escribí tu nombre.']);
        $this->enviar(['telefono' => '12'])->assertStatus(422)->assertJson(['error' => 'Escribí un teléfono o WhatsApp válido para que podamos contactarte.']);
        $this->enviar(['entrega_tipo' => 'envio', 'direccion_entrega' => ''])->assertStatus(422)->assertJson(['error' => 'Indicá la dirección de entrega.']);
        $this->enviar(['forma_pago' => 'cripto'])->assertStatus(422)->assertJson(['error' => 'Elegí cómo vas a pagar.']);
        $this->enviar(['items' => []])->assertStatus(422)->assertJson(['error' => 'Tu carrito está vacío.']);
        $this->enviar(['items' => [['c' => 'A1', 'q' => 0]]])->assertStatus(422);

        $this->assertSame(0, TiendaPedido::count());
    }

    public function test_rechaza_productos_que_no_estan_publicados_o_sin_stock(): void
    {
        $this->producto('C3', ['descr' => 'AGOTADO'], 0);

        $this->enviar(['items' => [['c' => 'NOEXISTE', 'q' => 1]]])->assertStatus(422)->assertJsonPath('error', 'Un producto de tu carrito ya no está disponible. Quitalo e intentá otra vez.');
        $this->enviar(['items' => [['c' => 'C3', 'q' => 1]]])->assertStatus(422);
        $this->assertSame(0, TiendaPedido::count());
    }

    public function test_acepta_mas_cantidad_que_el_stock_porque_decide_el_vendedor(): void
    {
        $this->enviar(['items' => [['c' => 'B2', 'q' => 50]]])->assertOk();

        $this->assertSame(50.0, TiendaPedido::with('items')->firstOrFail()->items[0]->cantidad);
    }

    public function test_el_campo_trampa_descarta_el_pedido_de_un_robot(): void
    {
        $this->enviar(['web' => 'http://spam.example'])->assertOk()->assertJson(['ok' => true]);

        $this->assertSame(0, TiendaPedido::count());
    }

    public function test_rechaza_envios_desde_otro_sitio(): void
    {
        $this->enviar([], ['Origin' => 'https://otro-sitio.example'])->assertForbidden();

        $this->assertSame(0, TiendaPedido::count());
    }

    public function test_limita_los_pedidos_seguidos_de_una_misma_persona(): void
    {
        $this->enviar()->assertOk();
        $this->enviar()->assertOk();
        $this->enviar()->assertOk();
        $this->enviar()->assertStatus(429);
    }

    public function test_el_cliente_ve_la_confirmacion_con_su_enlace_privado(): void
    {
        $p = $this->pedido();
        auth()->logout();

        $this->get('/tienda/boutique/pedido/' . $p->token)->assertOk()
            ->assertSee('¡Recibimos tu pedido!')->assertSee('WEB-00001')->assertSee('BASE FLUIDA')->assertSee('Gs. 125.000');
        $this->get('/tienda/boutique/pedido/' . str_repeat('a', 32))->assertNotFound();
    }

    public function test_el_carrito_en_modo_pedido_no_necesita_whatsapp(): void
    {
        auth()->logout();
        $this->assertSame('', $this->tienda->whatsappDigitos());

        $this->get('/tienda/boutique')->assertOk()->assertSee('"modo":"pedido"', false)->assertSee('data-cart-open', false);

        $this->tienda->update(['modo_carrito' => 'whatsapp']);
        $this->get('/tienda/boutique')->assertOk()->assertDontSee('data-cart-open', false);   // como antes: sin número no hay carrito
    }

    // ───────────── El vendedor genera la venta ─────────────

    public function test_sin_modulo_de_caja_la_venta_queda_pendiente_de_cobro_y_descuenta_stock(): void
    {
        $p = (new PedidosTienda)->generarVenta($this->pedido(), $this->usuario);

        $this->assertSame('vendido', $p->estado);
        $this->assertFalse($p->cobrado);
        $venta = DB::connection('delphi')->table('invo1')->where('invnr', $p->venta_invnr)->first();
        $this->assertSame(['4', null, 125000.0, 49000.0], [$venta->flag, $venta->cajanr, (float) $venta->total, (float) $venta->ctotal]);
        $this->assertSame(0, DB::connection('delphi')->table('cajareg')->count());
        $this->assertSame(2, DB::connection('delphi')->table('invo2')->where('invnr', $p->venta_invnr)->count());
        $this->assertSame([8.0, 4.0], [$this->stock('A1'), $this->stock('B2')]);

        // Aparece en Caja → Cobros para que la cajera la cobre
        $this->assertContains($p->venta_invnr, array_column((new CobrosPendientes)->listar('hoy')['ventas'], 'invnr'));
    }

    public function test_con_modulo_de_caja_se_cobra_con_la_forma_de_pago_elegida(): void
    {
        $this->empresa->update(['modulo_caja_enabled' => true]);

        $p = (new PedidosTienda)->generarVenta($this->pedido(), $this->usuario, 'tarjeta');

        $this->assertTrue($p->cobrado);
        $this->assertSame('tarjeta', $p->forma_cobro);
        $caja = DB::connection('delphi')->table('cajareg')->first();
        $this->assertSame([0.0, 0.0, 125000.0, 'PC'], [(float) $caja->paygs, (float) $caja->paytr, (float) $caja->paytj, $caja->op]);
        $this->assertSame($caja->cajanr, DB::connection('delphi')->table('invo1')->where('invnr', $p->venta_invnr)->value('cajanr'));
    }

    public function test_con_caja_sin_elegir_usa_la_forma_de_pago_del_cliente(): void
    {
        $this->empresa->update(['modulo_caja_enabled' => true]);

        $p = (new PedidosTienda)->generarVenta($this->pedido(), $this->usuario);

        $this->assertSame('transferencia', $p->forma_cobro);
        $this->assertSame(125000.0, (float) DB::connection('delphi')->table('cajareg')->value('paytr'));
    }

    public function test_la_venta_queda_a_nombre_del_vendedor_y_crea_el_cliente(): void
    {
        DB::connection('delphi')->table('personal')->insert(['pernr' => '007', 'pername' => 'Luz']);
        $this->usuario->update(['personal_id' => '007']);

        $p = (new PedidosTienda)->generarVenta($this->pedido(['ruc' => '4567890-1']), $this->usuario);

        $venta = DB::connection('delphi')->table('invo1')->where('invnr', $p->venta_invnr)->first();
        $this->assertSame('007', $venta->pernr);
        $cliente = DB::connection('delphi')->table('cliente')->where('custnr', $venta->custnr)->first();
        $this->assertSame(['Ana Benítez', '+595981123456', '4567890-1'], [$cliente->custname, $cliente->telef1, $cliente->ruc]);
    }

    public function test_reutiliza_el_cliente_que_ya_existe_por_telefono(): void
    {
        DB::connection('delphi')->table('cliente')->insert(['custnr' => '0050', 'custname' => 'ANA B.', 'celular1' => '0981-123456']);

        $p = (new PedidosTienda)->generarVenta($this->pedido(), $this->usuario);

        $this->assertSame('0050', $p->cliente_delphi);
    }

    public function test_no_se_puede_generar_dos_veces(): void
    {
        $p = $this->pedido();
        (new PedidosTienda)->generarVenta($p, $this->usuario);

        $this->expectException(ReglaDeNegocio::class);
        (new PedidosTienda)->generarVenta($p, $this->usuario);
    }

    public function test_sin_stock_suficiente_avisa_y_el_pedido_sigue_pendiente(): void
    {
        $p = $this->pedido(['items' => [['c' => 'B2', 'q' => 9]]]);

        try {
            (new PedidosTienda)->generarVenta($p, $this->usuario);
            $this->fail('Debía avisar que falta stock');
        } catch (ReglaDeNegocio $e) {
            $this->assertStringContainsString('No hay stock suficiente de LABIAL ROJO', $e->getMessage());
        }

        $this->assertSame('pendiente', $p->fresh()->estado);
        $this->assertSame(0, DB::connection('delphi')->table('invo1')->count());
        $this->assertSame(5.0, $this->stock('B2'));
    }

    public function test_anular_solo_los_pendientes_y_el_cliente_ve_el_motivo(): void
    {
        $p = $this->pedido();
        (new PedidosTienda)->anular($p, $this->usuario, 'Sin stock del tono');

        $this->assertSame('anulado', $p->fresh()->estado);
        $this->assertSame([10.0, 5.0], [$this->stock('A1'), $this->stock('B2')]);
        auth()->logout();
        $this->get('/tienda/boutique/pedido/' . $p->token)->assertSee('Pedido anulado')->assertSee('Sin stock del tono');

        $this->expectException(ReglaDeNegocio::class);
        (new PedidosTienda)->anular($p->fresh(), $this->usuario, 'otra vez');
    }

    // ───────────── Pantalla del panel ─────────────

    public function test_el_vendedor_ve_los_pedidos_de_su_empresa_y_genera_la_venta(): void
    {
        $p = $this->pedido();
        $otra = \App\Models\Empresa::create(['nombre' => 'Otra', 'db_name' => 'otra']);
        TiendaPedido::create(['empresa_id' => $otra->id, 'numero' => 1, 'token' => str_repeat('b', 32), 'nombre_cliente' => 'Ajeno', 'telefono' => '1', 'total' => 1]);

        $vendedor = User::create(['name' => 'Vende', 'email' => 'v@test.com', 'password' => bcrypt('x'), 'empresa_id' => $this->empresa->id,
            'role' => 'vendedor', 'accesos' => ['pedidos_tienda' => true]]);
        $this->actingAs($vendedor);

        $this->get(TiendaPedidoResource::getUrl('index'))->assertOk()->assertSee('Ana Benítez')->assertDontSee('Ajeno');

        Livewire::test(ListTiendaPedidos::class)->callTableAction('generar', $p);

        $this->assertSame('vendido', $p->fresh()->estado);
        $this->assertNotNull($p->fresh()->venta_invnr);
    }

    public function test_con_caja_el_vendedor_elige_la_forma_de_pago_en_la_pantalla(): void
    {
        $this->empresa->update(['modulo_caja_enabled' => true]);
        $this->usuario->unsetRelation('empresa');
        $p = $this->pedido();

        Livewire::test(ListTiendaPedidos::class)->callTableAction('generar', $p, ['cobrar' => 'efectivo']);

        $this->assertSame('efectivo', $p->fresh()->forma_cobro);
        $this->assertSame(125000.0, (float) DB::connection('delphi')->table('cajareg')->value('paygs'));
    }

    public function test_sin_el_acceso_no_entra_a_la_pantalla(): void
    {
        $sin = User::create(['name' => 'X', 'email' => 'x@test.com', 'password' => bcrypt('x'), 'empresa_id' => $this->empresa->id,
            'role' => 'vendedor', 'accesos' => ['ventas' => true]]);
        $this->actingAs($sin);

        $this->get(TiendaPedidoResource::getUrl('index'))->assertForbidden();
    }

    // ───────────── WhatsApp sigue funcionando igual con el núcleo compartido ─────────────

    public function test_el_pedido_de_whatsapp_pagado_sigue_generando_la_venta(): void
    {
        $this->empresa->update(['modulo_caja_enabled' => true]);
        $contacto = WaContacto::create(['empresa_id' => $this->empresa->id, 'telefono' => '595981999888', 'nombre' => 'Rosa']);
        $wa = WaPedido::create(['empresa_id' => $this->empresa->id, 'contacto_id' => $contacto->id, 'estado' => 'pendiente', 'nombre_cliente' => 'Rosa',
            'telefono' => '595981999888', 'entrega_tipo' => 'retiro', 'forma_pago' => 'efectivo', 'total' => 50000]);
        $wa->items()->create(['item' => 'A1', 'descr' => 'BASE FLUIDA', 'cantidad' => 1, 'precio' => 50000, 'subtotal' => 50000]);

        $invnr = (new VentaDelphiService($this->empresa->fresh()))->pagar($wa, $this->usuario);

        $this->assertSame('pagado', $wa->fresh()->estado);
        $this->assertSame(9.0, $this->stock('A1'));
        $this->assertSame(50000.0, (float) DB::connection('delphi')->table('cajareg')->value('paygs'));
        $this->assertNotNull(DB::connection('delphi')->table('invo1')->where('invnr', $invnr)->value('cajanr'));
    }
}
