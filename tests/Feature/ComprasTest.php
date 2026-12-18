<?php

namespace Tests\Feature;

use App\Filament\Pages\NuevaCompraPage;
use App\Filament\Resources\CompraResource;
use App\Filament\Resources\CompraResource\Pages\ListCompras;
use App\Models\User;
use App\Services\Compras\CompraInvalida;
use App\Services\Compras\RegistroCompra;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\Concerns\BaseDelphiSqlite;
use Tests\TestCase;

/**
 * Compras de mercaderías (compra1 / compra2). En MySQL los triggers de Delphi generan el número, mueven el stock,
 * actualizan el producto y revierten todo al anular: acá se imitan en SQLite para probar lo que hace la web.
 */
class ComprasTest extends TestCase
{
    use BaseDelphiSqlite, RefreshDatabase;

    private RegistroCompra $compras;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00'));
        $this->prepararDelphi();
        $this->prepararEmpresa(['db_name' => config('database.connections.delphi.database')], ['compras' => true]);
        $this->tablasCompras();

        $d = DB::connection('delphi');
        $d->table('deposito')->insert(['deponr' => 'D02', 'depo_nombre' => 'Sucursal']);
        $d->table('proveedor')->insert([
            ['suppnr' => '001', 'suppname' => 'DISTRIBUIDORA SUR', 'ruc' => '80012345-6', 'plazo_credito' => 15, 'deuda' => 1000000, 'activo' => 1],
            ['suppnr' => '002', 'suppname' => 'COSMETICOS SA', 'ruc' => '80099999-1', 'plazo_credito' => 0, 'deuda' => 0, 'activo' => 1],
        ]);
        $d->table('banco')->insert(['bancnr' => '1', 'banco_nombre' => 'Banco Solar']);
        $d->table('banco_cuenta')->insert(['cuentanr' => '1', 'bancnr' => '1', 'nombre_titular' => 'Empresa', 'saldo' => 5000000]);

        $this->producto('A1', ['descr' => 'BASE FLUIDA', 'costo' => 20000, 'precio1' => 30000, 'precio2' => 32000, 'precio3' => 35000, 'precio4' => 99000, 'iva' => 10, 'unit' => 'Unidad'], 4);
        $this->producto('B2', ['descr' => 'LABIAL ROJO', 'costo' => 8000, 'precio3' => 15000, 'iva' => 10], 0);
        $this->compras = new RegistroCompra;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Tablas de compras con las columnas que usa la web y triggers que imitan a los de Delphi. */
    private function tablasCompras(): void
    {
        $s = Schema::connection('delphi');
        $s->table('items', function ($t) {
            $t->decimal('rcosto', 14, 4)->default(0);
            $t->decimal('precio4', 14, 4)->default(0);
            $t->tinyInteger('activo')->default(0);
            $t->string('usuario', 20)->nullable();
        });
        $s->create('proveedor', function ($t) {
            $t->increments('nro');
            $t->string('suppnr', 6);
            $t->string('suppname', 50)->nullable();
            $t->string('ruc', 20)->nullable();
            $t->smallInteger('plazo_credito')->default(0);
            $t->decimal('deuda', 14, 4)->default(0);
            $t->tinyInteger('activo')->default(1);
        });
        $s->create('compra1', function ($t) {
            $t->increments('nro');
            foreach (['compnr', 'comprobante', 'timbrado', 'suppnr', 'usuario', 'mod_user', 'pc_id', 'motivo_anulacion'] as $c) {
                $t->string($c, 200)->nullable();
            }
            foreach (['total', 'total0', 'saldo', 'ttlpago', 'ttlcaja'] as $c) {
                $t->decimal($c, 14, 4)->default(0);
            }
            $t->string('depo', 4)->default('');
            $t->date('fecha')->nullable();
            $t->date('fecha_vncto')->nullable();
            $t->smallInteger('plazo_credito')->default(0);
            $t->smallInteger('items')->default(0);
            $t->string('tipo_compra', 2)->default('1');
            $t->string('forma_pago', 2)->default('1');
            $t->tinyInteger('origen')->default(1);
            $t->tinyInteger('anulado')->default(0);
            $t->text('obs')->nullable();
        });
        $s->create('compra2', function ($t) {
            $t->increments('nro');
            foreach (['compnr', 'item', 'scode', 'scode1', 'descr', 'grupnr', 'suppnr', 'unit', 'depo', 'mod_user'] as $c) {
                $t->string($c, 100)->nullable();
            }
            foreach (['costo', 'rcosto', 'acosto', 'xacosto', 'precio1', 'precio2', 'precio3', 'precio4', 'qty', 'pcs', 'pack'] as $c) {
                $t->decimal($c, 14, 4)->default(0);
            }
            $t->tinyInteger('iva')->default(0);
            $t->date('fecha')->nullable();
            $t->tinyInteger('anulado')->default(0);
        });
        $s->create('caja_central_movimientos', function ($t) {
            $t->increments('id');
            foreach (['tipo', 'origen', 'descripcion', 'usuario', 'fecha', 'estado', 'id_origen'] as $c) {
                $t->string($c, 100)->nullable();
            }
            $t->decimal('monto_guarani', 15, 4)->default(0);
        });
        $s->create('banco', function ($t) {
            $t->increments('nro');
            $t->string('bancnr', 6);
            $t->string('banco_nombre', 60)->nullable();
        });
        $s->create('banco_cuenta', function ($t) {
            $t->increments('nro');
            $t->string('cuentanr', 15);
            $t->string('bancnr', 6);
            $t->string('nombre_titular', 60)->nullable();
            $t->decimal('saldo', 14, 4)->default(0);
        });
        $s->create('banco_mov', function ($t) {
            $t->increments('nro');
            foreach (['cuentanr', 'bancnr', 'obs', 'referencia', 'flag', 'tipo', 'categoria', 'hora', 'usuario', 'origen', 'id_origen'] as $c) {
                $t->string($c, 100)->nullable();
            }
            $t->decimal('monto', 14, 4)->default(0);
            $t->decimal('saldo', 14, 3)->nullable();
            $t->tinyInteger('conciliado')->default(0);
            $t->date('fecha')->nullable();
        });
        $s->create('cuentas_apagar', function ($t) {
            $t->increments('nro');
            $t->string('compnr', 16)->nullable();
            $t->decimal('pago', 14, 4)->default(0);
        });

        $db = $s->getConnection();
        $db->unprepared("CREATE TRIGGER compra1_compnr AFTER INSERT ON compra1 WHEN NEW.compnr IS NULL BEGIN
            UPDATE compra1 SET compnr = '101226' || printf('%06d', NEW.nro) WHERE nro = NEW.nro; END");
        $db->unprepared("CREATE TRIGGER compra2_ins AFTER INSERT ON compra2 BEGIN
            UPDATE items SET stock = stock + NEW.qty, costo = NEW.costo, acosto = NEW.acosto, precio1 = NEW.precio1, precio2 = NEW.precio2,
                precio3 = NEW.precio3, precio4 = NEW.precio4, iva = NEW.iva, descr = NEW.descr, unit = NEW.unit WHERE item = NEW.item;
            UPDATE itemsdepo SET qty = qty + NEW.qty WHERE item = NEW.item AND depo = NEW.depo;
            INSERT INTO itemsdepo (depo, item, qty) SELECT NEW.depo, NEW.item, NEW.qty WHERE NOT EXISTS (SELECT 1 FROM itemsdepo WHERE item = NEW.item AND depo = NEW.depo);
            END");
        $db->unprepared("CREATE TRIGGER compra2_anular AFTER UPDATE ON compra2 WHEN NEW.anulado = 1 AND OLD.anulado = 0 BEGIN
            UPDATE items SET stock = stock - OLD.qty WHERE item = OLD.item;
            UPDATE itemsdepo SET qty = qty - OLD.qty WHERE item = OLD.item AND depo = OLD.depo; END");
        $db->unprepared("CREATE TRIGGER compra1_anular AFTER UPDATE ON compra1 WHEN NEW.anulado = 1 AND OLD.anulado = 0 BEGIN
            UPDATE compra2 SET anulado = 1 WHERE compnr = OLD.compnr;
            UPDATE proveedor SET deuda = deuda - OLD.total WHERE suppnr = NEW.suppnr;
            DELETE FROM caja_central_movimientos WHERE NEW.tipo_compra = '1' AND NEW.forma_pago = '1' AND id_origen = OLD.nro AND origen = 'Compras';
            DELETE FROM banco_mov WHERE NEW.tipo_compra = '1' AND NEW.forma_pago = '2' AND id_origen = OLD.nro AND LOWER(origen) = 'compras'; END");
        $db->unprepared("CREATE TRIGGER banco_mov_ins AFTER INSERT ON banco_mov WHEN NEW.tipo = 'S' BEGIN
            UPDATE banco_cuenta SET saldo = saldo - NEW.monto WHERE cuentanr = NEW.cuentanr AND bancnr = NEW.bancnr; END");
    }

    private function cab(array $extra = []): array
    {
        return array_merge([
            'suppnr' => '001', 'con_factura' => true, 'comprobante' => '001-002-0004567', 'timbrado' => '12345678',
            'fecha' => '2026-12-09', 'depo' => 'D02', 'condicion' => 'contado', 'forma_pago' => '1',
        ], $extra);
    }

    private function lineas(): array
    {
        return [
            ['item' => 'A1', 'descr' => 'BASE FLUIDA', 'qty' => 6, 'costo' => 21000, 'precio1' => 31000, 'precio2' => 33000, 'precio3' => 38000],
            ['item' => 'B2', 'descr' => 'LABIAL ROJO', 'qty' => 10, 'costo' => 8000, 'precio1' => 0, 'precio2' => 0, 'precio3' => 15000],
        ];
    }

    private function d()
    {
        return DB::connection('delphi');
    }

    private function stock(string $item, string $depo = 'D02'): float
    {
        return (float) $this->d()->table('itemsdepo')->where('item', $item)->where('depo', $depo)->value('qty');
    }

    // ───────────── Registrar ─────────────

    public function test_compra_contado_en_efectivo_con_factura(): void
    {
        $r = $this->compras->registrar($this->cab(), $this->lineas(), $this->usuario);

        $this->assertSame(206000.0, $r['total']);
        $c = $this->d()->table('compra1')->where('nro', $r['nro'])->first();
        $this->assertSame($r['compnr'], $c->compnr);
        $this->assertSame(['001', '001-002-0004567', '12345678', 'D02', '2026-12-09', '1', '1', 'WB'],
            [$c->suppnr, $c->comprobante, $c->timbrado, $c->depo, $c->fecha, $c->tipo_compra, $c->forma_pago, $c->pc_id]);
        $this->assertSame([206000.0, 0.0, 206000.0, 2], [(float) $c->total, (float) $c->saldo, (float) $c->ttlpago, (int) $c->items]);

        // Stock al depósito elegido; costo y precios del producto actualizados; lo demás del producto se conserva
        $this->assertSame([6.0, 10.0, 4.0], [$this->stock('A1'), $this->stock('B2'), $this->stock('A1', 'D01')]);
        $a1 = $this->d()->table('items')->where('item', 'A1')->first();
        $this->assertSame([21000.0, 31000.0, 33000.0, 38000.0, 99000.0, 10, 'BASE FLUIDA', 'Unidad'],
            [(float) $a1->costo, (float) $a1->precio1, (float) $a1->precio2, (float) $a1->precio3, (float) $a1->precio4, (int) $a1->iva, $a1->descr, $a1->unit]);

        // Egreso en la caja central, igual que Delphi
        $m = $this->d()->table('caja_central_movimientos')->first();
        $this->assertSame(['Egreso', 'Compras', -206000.0, (string) $r['nro'], 'Compra contado Prov. DISTRIBUIDORA SUR'],
            [$m->tipo, $m->origen, (float) $m->monto_guarani, $m->id_origen, $m->descripcion]);
        $this->assertSame(0, $this->d()->table('banco_mov')->count());
        $this->assertSame(1000000.0, (float) $this->d()->table('proveedor')->where('suppnr', '001')->value('deuda'));   // no se toca
    }

    public function test_compra_contado_por_transferencia_descuenta_la_cuenta_bancaria(): void
    {
        $r = $this->compras->registrar($this->cab(['forma_pago' => '2', 'cuenta' => '1|1', 'referencia' => 'TR-555']), $this->lineas(), $this->usuario);

        $m = $this->d()->table('banco_mov')->first();
        $this->assertSame(['1', '1', 206000.0, 'S', 'Compras', 'compras', (string) $r['nro'], 'TR-555'],
            [$m->cuentanr, $m->bancnr, (float) $m->monto, $m->tipo, $m->categoria, $m->origen, $m->id_origen, $m->referencia]);
        $this->assertStringContainsString('Factura:001-002-0004567', $m->obs);
        $this->assertSame(4794000.0, (float) $this->d()->table('banco_cuenta')->value('saldo'));
        $this->assertSame(0, $this->d()->table('caja_central_movimientos')->count());
    }

    public function test_compra_a_credito_queda_con_saldo_y_vencimiento(): void
    {
        $r = $this->compras->registrar($this->cab(['condicion' => 'credito', 'vencimiento' => '2026-12-24']), $this->lineas(), $this->usuario);

        $c = $this->d()->table('compra1')->where('nro', $r['nro'])->first();
        $this->assertSame(['2', 206000.0, 0.0, '2026-12-24', 15], [$c->tipo_compra, (float) $c->saldo, (float) $c->ttlpago, $c->fecha_vncto, (int) $c->plazo_credito]);
        $this->assertSame(0, $this->d()->table('caja_central_movimientos')->count() + $this->d()->table('banco_mov')->count());
        $this->assertSame(1000000.0, (float) $this->d()->table('proveedor')->where('suppnr', '001')->value('deuda'));
    }

    public function test_sin_factura_no_guarda_comprobante(): void
    {
        $r = $this->compras->registrar($this->cab(['con_factura' => false, 'comprobante' => '001-001-0000001']), $this->lineas(), $this->usuario);

        $c = $this->d()->table('compra1')->where('nro', $r['nro'])->first();
        $this->assertNull($c->comprobante);
        $this->assertNull($c->timbrado);
    }

    public function test_cantidades_con_decimales_y_total_redondeado(): void
    {
        $r = $this->compras->registrar($this->cab(), [['item' => 'A1', 'qty' => 2.5, 'costo' => 10333, 'precio1' => 0, 'precio2' => 0, 'precio3' => 35000]], $this->usuario);

        $this->assertSame(25833.0, $r['total']);
        $this->assertSame(2.5, $this->stock('A1'));
    }

    /** @dataProvider casosInvalidos */
    public function test_valida_la_compra(array $cab, ?array $lineas, string $mensaje): void
    {
        try {
            $this->compras->registrar($this->cab($cab), $lineas ?? $this->lineas(), $this->usuario);
            $this->fail('Debía rechazar la compra');
        } catch (CompraInvalida $e) {
            $this->assertStringContainsString($mensaje, $e->getMessage());
        }
        $this->assertSame(0, $this->d()->table('compra1')->count());
    }

    public static function casosInvalidos(): array
    {
        return [
            'sin proveedor'        => [['suppnr' => ''], null, 'Elegí el proveedor'],
            'fecha futura'         => [['fecha' => '2026-12-11'], null, 'no puede ser futura'],
            'deposito inexistente' => [['depo' => 'X9'], null, 'Elegí el depósito'],
            'factura mal escrita'  => [['comprobante' => '1-1-23'], null, 'formato 001-001-0000123'],
            'timbrado corto'       => [['timbrado' => '123'], null, 'timbrado tiene 8 dígitos'],
            'transferencia sin cuenta' => [['forma_pago' => '2', 'cuenta' => ''], null, 'cuenta bancaria'],
            'vencimiento anterior' => [['condicion' => 'credito', 'vencimiento' => '2026-12-01'], null, 'no puede ser anterior'],
            'sin productos'        => [[], [], 'Agregá al menos un producto'],
            'cantidad cero'        => [[], [['item' => 'A1', 'descr' => 'BASE FLUIDA', 'qty' => 0, 'costo' => 1]], 'Indicá la cantidad de BASE FLUIDA'],
            'producto inexistente' => [[], [['item' => 'ZZ', 'qty' => 1, 'costo' => 1]], 'no existe'],
            'total cero'           => [[], [['item' => 'A1', 'qty' => 1, 'costo' => 0]], 'mayor a cero'],
        ];
    }

    public function test_no_permite_cargar_dos_veces_la_misma_factura_del_proveedor(): void
    {
        $this->compras->registrar($this->cab(), $this->lineas(), $this->usuario);

        $this->expectExceptionMessage('ya está cargada');
        $this->compras->registrar($this->cab(), $this->lineas(), $this->usuario);
    }

    // ───────────── Producto nuevo ─────────────

    public function test_registra_un_producto_nuevo_y_se_puede_comprar(): void
    {
        $codigo = $this->compras->crearProducto(['descr' => 'rimel negro', 'scode1' => '7791234567890', 'grupnr' => 'MK', 'unit' => 'Unidad',
            'iva' => '10', 'costo' => 12000, 'precio1' => 0, 'precio2' => 0, 'precio3' => 22000], $this->usuario);

        $p = $this->d()->table('items')->where('item', $codigo)->first();
        $this->assertSame(['RIMEL NEGRO', '7791234567890', 'MK', 0.0, 22000.0, 1], [$p->descr, $p->scode1, $p->grupnr, (float) $p->stock, (float) $p->precio3, (int) $p->activo]);

        $linea = $this->compras->lineaDe($codigo);
        $linea['qty'] = 12;
        $this->compras->registrar($this->cab(), [$linea], $this->usuario);
        $this->assertSame(12.0, $this->stock($codigo));
    }

    public function test_el_codigo_nuevo_sigue_al_ultimo_numerico(): void
    {
        $this->producto('0000041');

        $this->assertSame('0000042', $this->compras->crearProducto(['descr' => 'NUEVO', 'iva' => 10, 'costo' => 1, 'precio3' => 2], $this->usuario));
    }

    public function test_no_registra_un_codigo_de_barras_repetido(): void
    {
        $this->d()->table('items')->where('item', 'A1')->update(['scode1' => '7790001']);

        $this->expectExceptionMessage('ya es del producto BASE FLUIDA');
        $this->compras->crearProducto(['descr' => 'OTRA', 'scode1' => '7790001'], $this->usuario);
    }

    // ───────────── Buscar ─────────────

    public function test_busca_productos_por_codigo_de_barras_o_descripcion_con_el_stock_del_deposito(): void
    {
        $this->d()->table('items')->where('item', 'B2')->update(['scode1' => '7791111']);

        $r = $this->compras->buscarProductos('7791111', 'D01');
        $this->assertSame(['B2'], array_column($r, 'item'));
        $this->assertTrue($r[0]['exacto']);

        $r = $this->compras->buscarProductos('base flu', 'D01');
        $this->assertSame(['A1'], array_column($r, 'item'));
        $this->assertSame(4.0, $r[0]['stock']);
    }

    // ───────────── Anular ─────────────

    public function test_anular_contado_devuelve_el_stock_y_borra_el_egreso_sin_cambiar_la_deuda(): void
    {
        $r = $this->compras->registrar($this->cab(), $this->lineas(), $this->usuario);

        $this->compras->anular($r['nro'], 'Factura cargada por error', $this->usuario);

        $c = $this->d()->table('compra1')->where('nro', $r['nro'])->first();
        $this->assertSame([1, 'Factura cargada por error'], [(int) $c->anulado, $c->motivo_anulacion]);
        $this->assertSame([0.0, 0.0], [$this->stock('A1'), $this->stock('B2')]);
        $this->assertSame(0, $this->d()->table('caja_central_movimientos')->count());
        $this->assertSame(1000000.0, (float) $this->d()->table('proveedor')->where('suppnr', '001')->value('deuda'));
    }

    public function test_anular_transferencia_devuelve_el_saldo_de_la_cuenta(): void
    {
        $r = $this->compras->registrar($this->cab(['forma_pago' => '2', 'cuenta' => '1|1']), $this->lineas(), $this->usuario);

        $this->compras->anular($r['nro'], 'Error', $this->usuario);

        $this->assertSame(0, $this->d()->table('banco_mov')->count());
        $this->assertSame(5000000.0, (float) $this->d()->table('banco_cuenta')->value('saldo'));
    }

    public function test_anular_una_compra_de_delphi_deja_que_el_trigger_ajuste_la_deuda(): void
    {
        $r = $this->compras->registrar($this->cab(['condicion' => 'credito', 'vencimiento' => '2026-12-30']), $this->lineas(), $this->usuario);
        $this->d()->table('compra1')->where('nro', $r['nro'])->update(['pc_id' => '68']);   // como si la hubiera cargado Delphi

        $this->compras->anular($r['nro'], 'Error', $this->usuario);

        $this->assertSame(794000.0, (float) $this->d()->table('proveedor')->where('suppnr', '001')->value('deuda'));
    }

    public function test_no_anula_un_credito_con_pagos_ni_dos_veces(): void
    {
        $r = $this->compras->registrar($this->cab(['condicion' => 'credito', 'vencimiento' => '2026-12-30']), $this->lineas(), $this->usuario);
        $this->d()->table('cuentas_apagar')->insert(['compnr' => $r['compnr'], 'pago' => 1000]);

        try {
            $this->compras->anular($r['nro'], 'x', $this->usuario);
            $this->fail('Debía rechazar');
        } catch (CompraInvalida $e) {
            $this->assertStringContainsString('ya tiene pagos', $e->getMessage());
        }

        $this->d()->table('cuentas_apagar')->delete();
        $this->compras->anular($r['nro'], 'x', $this->usuario);
        $this->expectExceptionMessage('ya está anulada');
        $this->compras->anular($r['nro'], 'x', $this->usuario);
    }

    // ───────────── Pantallas ─────────────

    public function test_la_pantalla_carga_la_compra_completa(): void
    {
        Livewire::test(NuevaCompraPage::class)
            ->fillForm($this->cab())
            ->set('buscar', 'A1')->call('agregarPrimero')
            ->set('buscar', 'A1')->call('agregarPrimero')          // el mismo producto suma cantidad
            ->set('lineas.0.costo', 22000)
            ->assertSet('lineas.0.qty', 2.0)
            ->call('guardar')
            ->assertHasNoErrors()
            ->assertRedirect();

        $this->assertSame(44000.0, (float) $this->d()->table('compra1')->value('total'));
        $this->assertSame(2.0, $this->stock('A1'));
    }

    public function test_la_pantalla_registra_un_producto_nuevo_y_lo_agrega(): void
    {
        Livewire::test(NuevaCompraPage::class)
            ->callAction('nuevoProducto', ['descr' => 'SERUM', 'iva' => '10', 'costo' => 5000, 'precio3' => 9000])
            ->assertHasNoActionErrors()
            ->assertCount('lineas', 1)
            ->assertSet('lineas.0.descr', 'SERUM');
    }

    public function test_la_pantalla_muestra_el_error_de_validacion(): void
    {
        Livewire::test(NuevaCompraPage::class)
            ->fillForm($this->cab())
            ->call('guardar')
            ->assertNotified('No se pudo guardar la compra');

        $this->assertSame(0, $this->d()->table('compra1')->count());
    }

    public function test_registra_un_proveedor_nuevo_desde_la_compra(): void
    {
        Schema::connection('delphi')->table('proveedor', function ($t) {
            foreach (['shortname', 'contacto', 'identidad', 'telef1', 'celular1', 'email', 'website', 'addr', 'ciudad', 'pais', 'mod_user', 'obs'] as $c) {
                $t->string($c, 80)->nullable();
            }
            $t->decimal('limite_credito', 14, 4)->default(0);
        });
        $this->usuario->forceFill(['accesos' => array_merge((array) $this->usuario->accesos, ['proveedores' => true])])->save();

        Livewire::test(NuevaCompraPage::class)
            ->callFormComponentAction('suppnr', 'createOption', ['tipo_doc' => 'ruc', 'documento' => '80016875-5', 'suppname' => 'Mayorista Nuevo', 'plazo_credito' => 0])
            ->assertHasNoFormComponentActionErrors()
            ->assertFormSet(['suppnr' => '003']);

        $this->assertSame('MAYORISTA NUEVO', $this->d()->table('proveedor')->where('suppnr', '003')->value('suppname'));
    }

    public function test_compras_realizadas_lista_y_anula(): void
    {
        $r = $this->compras->registrar($this->cab(), $this->lineas(), $this->usuario);

        $this->get(CompraResource::getUrl('index'))->assertOk()->assertSee($r['compnr'])->assertSee('DISTRIBUIDORA SUR');
        $this->get(CompraResource::getUrl('view', ['record' => $r['nro']]))->assertOk()->assertSee('BASE FLUIDA')->assertSee('001-002-0004567');

        Livewire::test(ListCompras::class)->callTableAction('anular', $r['nro'], ['motivo' => 'Duplicada']);
        $this->assertSame(1, (int) $this->d()->table('compra1')->value('anulado'));
    }

    public function test_sin_el_acceso_no_entra(): void
    {
        $sin = User::create(['name' => 'V', 'email' => 'v@test.com', 'password' => bcrypt('x'), 'empresa_id' => $this->empresa->id,
            'role' => 'vendedor', 'accesos' => ['ventas' => true]]);
        $this->actingAs($sin);

        $this->get(NuevaCompraPage::getUrl())->assertForbidden();
        $this->get(CompraResource::getUrl('index'))->assertForbidden();
    }

    // ─── Celular ───

    public function test_el_codigo_leido_con_la_camara_agrega_el_producto(): void
    {
        DB::connection('delphi')->table('items')->where('item', 'A1')->update(['scode1' => '7840001112223']);

        $t = Livewire::test(NuevaCompraPage::class)->call('agregarCodigo', ' 7840001112223 ');
        $this->assertSame(['A1'], array_column($t->get('lineas'), 'item'));
        $this->assertSame('', $t->get('buscar'));

        // Otra lectura del mismo código suma uno a la cantidad
        $t->call('agregarCodigo', '7840001112223');
        $this->assertEquals(2, $t->get('lineas')[0]['qty']);
    }

    public function test_un_codigo_que_no_existe_avisa_y_queda_para_registrarlo(): void
    {
        Livewire::test(NuevaCompraPage::class)->call('agregarCodigo', '9999999999999')
            ->assertNotified('No encontramos ese producto')
            ->assertSet('buscar', '9999999999999')
            ->assertSet('lineas', []);
    }

    public function test_la_pantalla_trae_el_boton_de_camara_y_los_rotulos_para_el_celular(): void
    {
        Livewire::test(NuevaCompraPage::class)->call('agregar', 'A1')
            ->assertSee('window.leerCodigoBarras', false)
            ->assertSee('data-label="Costo unit."', false)
            ->assertSee('data-label="Precio 1"', false)
            ->assertSee('inputmode="decimal"', false);
    }
}
