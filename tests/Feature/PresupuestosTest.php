<?php

namespace Tests\Feature;

use App\Filament\Pages\PosPage;
use App\Filament\Pages\PresupuestoCrearPage;
use App\Filament\Resources\PresupuestoResource\Pages\ListPresupuestos;
use App\Filament\Resources\PresupuestoResource\Pages\ViewPresupuesto;
use App\Services\Ventas\PresupuestoInvalido;
use App\Services\Ventas\RegistroPresupuesto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\Concerns\BaseDelphiSqlite;
use Tests\TestCase;

/** Presupuestos: crear / editar / anular, WhatsApp con el detalle, PDF y "Pasar a ventas" desde el POS. */
class PresupuestosTest extends TestCase
{
    use BaseDelphiSqlite, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararDelphi();
        $this->prepararEmpresa(['modulo_caja_enabled' => false, 'presupuesto_validez' => 10, 'db_name' => config('database.connections.delphi.database')], ['presupuestos' => true]);

        $s = Schema::connection('delphi');
        $s->create('presupuesto1', function ($t) {
            $t->increments('nro');
            $t->string('presnr', 20)->nullable();
            foreach (['pernr', 'custnr', 'depo', 'obs', 'pc_id', 'mod_user', 'tipo_moneda', 'hora', 'tipo_venta', 'flag'] as $c) {
                $t->string($c, 200)->nullable();
            }
            foreach (['ctotal', 'totalv', 'total', 'grabada', 'exenta', 'dscto'] as $c) {
                $t->decimal($c, 14, 4)->default(0);
            }
            $t->date('fecha')->nullable();
            $t->integer('items')->default(0);
            $t->integer('pdscto')->default(0);
            foreach (['anulado', 'cerrado', 'enviado'] as $c) {
                $t->tinyInteger($c)->default(0);
            }
            $t->dateTime('mod_fecha')->nullable();
        });
        $s->create('presupuesto2', function ($t) {
            $t->increments('nro');
            foreach (['presnr', 'item', 'descr', 'obs', 'flag', 'depo', 'pc_id', 'mod_user', 'scode', 'tipo_precio', 'pernr', 'custnr', 'moneda'] as $c) {
                $t->string($c, 60)->nullable();
            }
            foreach (['pack', 'qty', 'costo', 'precio', 'preciov', 'dscto', 'qty1'] as $c) {
                $t->decimal($c, 14, 4)->nullable();
            }
            $t->date('fecha')->nullable();
            $t->integer('iva')->default(0);
            $t->integer('pdscto')->default(0);
            $t->integer('seq')->nullable();
            $t->tinyInteger('anulado')->default(0);
        });
        // Como los triggers de Delphi: presnr al insertar y renglones anulados al anular la cabecera
        $db = DB::connection('delphi');
        $db->statement("CREATE TRIGGER pres_nr AFTER INSERT ON presupuesto1 BEGIN UPDATE presupuesto1 SET presnr = printf('%07d', NEW.nro) WHERE nro = NEW.nro; END");
        $db->statement('CREATE TRIGGER pres_anula AFTER UPDATE ON presupuesto1 WHEN NEW.anulado = 1 BEGIN UPDATE presupuesto2 SET anulado = 1 WHERE presnr = NEW.presnr; END');

        $db->table('deposito')->insert(['deponr' => 'D01', 'depo_nombre' => 'CENTRAL']);
        $db->table('personal')->insert([['pernr' => '001', 'pername' => 'ANA'], ['pernr' => '002', 'pername' => 'LUIS']]);
        $db->table('cliente')->insert([
            ['custnr' => '0001', 'custname' => 'CLIENTE OCASIONAL', 'ruc' => null, 'celular1' => null],
            ['custnr' => '0002', 'custname' => 'CONSTRUCTORA SOL', 'ruc' => '80012345-6', 'celular1' => '0981 123 456'],
        ]);
        $this->producto('PEG', ['descr' => 'PEGAMENTO 25KG', 'precio3' => 60000, 'precio2' => 55000, 'precio1' => 50000, 'costo' => 40000, 'iva' => 10], 20);
        $this->producto('PISO', ['descr' => 'PORCELANATO 60X60', 'unit' => 'Metro', 'pack' => 1.6, 'precio3' => 85000, 'precio2' => 80000, 'precio1' => 75000, 'iva' => 10], 144);
    }

    private function d()
    {
        return DB::connection('delphi');
    }

    private function crear(array $lineas = [['item' => 'PEG', 'qty' => 3, 'precio' => 60000]], array $cab = []): string
    {
        return (new RegistroPresupuesto($this->usuario))->guardar($cab + ['custnr' => '0002', 'depo' => 'D01', 'pernr' => '002'], $lineas);
    }

    public function test_crea_el_presupuesto_desde_la_pantalla(): void
    {
        Livewire::test(PresupuestoCrearPage::class)
            ->assertSet('clienteId', null)                       // ya no preselecciona un cliente
            ->set('clienteBusqueda', 'sol')
            ->assertSee('CONSTRUCTORA SOL')
            ->call('elegirCliente', '0002')
            ->assertSet('clienteNombre', 'CONSTRUCTORA SOL')
            ->set('vendedorId', '002')
            ->call('agregar', 'PEG')
            ->assertSet('medida.accion', 'Agregar al presupuesto')
            ->assertSet('medida.sinStock', true)
            ->call('confirmarMedida', 30, 60000)                 // más que el stock: un presupuesto no lo bloquea
            ->assertSet('cart.0.qty', 30.0)
            ->set('pdscto', 10)
            ->set('obs', 'Entrega en obra')
            ->call('guardar')
            ->assertRedirect();

        $p = $this->d()->table('presupuesto1')->first();
        $this->assertSame(['0002', '002', 'D01', 'Entrega en obra', 'WB', 10], [$p->custnr, $p->pernr, $p->depo, $p->obs, $p->pc_id, (int) $p->pdscto]);
        $this->assertEqualsWithDelta(1800000 - 180000, (float) $p->total, 0.01);
        $this->assertEqualsWithDelta(180000, (float) $p->dscto, 0.01);
        $l = $this->d()->table('presupuesto2')->first();
        $this->assertSame([$p->presnr, 'PEG', 30.0, 1, '0002'], [$l->presnr, $l->item, (float) $l->qty, (int) $l->seq, $l->custnr]);
        $this->assertEqualsWithDelta(20, (float) $this->d()->table('itemsdepo')->where('item', 'PEG')->value('qty'), 0.001);   // no toca el stock
    }

    public function test_no_guarda_sin_cliente_ni_debajo_del_precio_minimo(): void
    {
        $this->expectException(PresupuestoInvalido::class);
        $this->crear([['item' => 'PEG', 'qty' => 1, 'precio' => 59000]]);   // nivel 3 por defecto: mínimo 60.000
    }

    public function test_sin_cliente_avisa(): void
    {
        Livewire::test(PresupuestoCrearPage::class)
            ->call('agregar', 'PEG')->call('confirmarMedida', 1, 60000)
            ->call('guardar')
            ->assertNotified('No se pudo guardar');
        $this->assertSame(0, $this->d()->table('presupuesto1')->count());
    }

    public function test_un_vendedor_presupuesta_a_su_nombre(): void
    {
        $this->usuario->forceFill(['personal_id' => '001'])->save();
        $presnr = $this->crear();
        $this->assertSame('001', $this->d()->table('presupuesto1')->where('presnr', $presnr)->value('pernr'));
        $this->assertSame('001', $this->d()->table('presupuesto2')->where('presnr', $presnr)->value('pernr'));
    }

    public function test_por_metro_se_guarda_en_metros_por_caja_cerrada(): void
    {
        $this->empresa->update(['venta_por_medida' => true]);
        $this->usuario->unsetRelation('empresa');

        Livewire::test(PresupuestoCrearPage::class)
            ->call('elegirCliente', '0002')
            ->call('agregar', 'PISO')
            ->assertSet('medida.metro', true)
            ->call('confirmarMedida', 29, 85000)
            ->assertSee('29 caja(s)')
            ->call('guardar');

        $l = $this->d()->table('presupuesto2')->first();
        $this->assertSame([46.4, 1.6], [(float) $l->qty, (float) $l->pack]);
        $leido = (new RegistroPresupuesto)->leer($l->presnr)['lineas'][0];
        $this->assertSame(29, $leido['cajas']);
    }

    public function test_edita_un_presupuesto_activo(): void
    {
        $presnr = $this->crear();

        Livewire::withQueryParams(['editar' => $presnr])->test(PresupuestoCrearPage::class)
            ->assertSet('clienteId', '0002')
            ->assertSet('cart.0.qty', 3.0)
            ->call('editarMedida', 0)
            ->call('confirmarMedida', 5, 62000)
            ->call('guardar');

        $this->assertSame(1, $this->d()->table('presupuesto1')->count());
        $this->assertSame(1, $this->d()->table('presupuesto2')->count());
        $this->assertEqualsWithDelta(310000, (float) $this->d()->table('presupuesto1')->value('total'), 0.01);
    }

    public function test_anula_y_ya_no_se_edita(): void
    {
        $presnr = $this->crear();
        $nro = $this->d()->table('presupuesto1')->value('nro');

        Livewire::test(ListPresupuestos::class)
            ->assertSee('CONSTRUCTORA SOL')
            ->callTableAction('anular', $nro);

        $this->assertSame(1, (int) $this->d()->table('presupuesto1')->value('anulado'));
        $this->assertSame(1, (int) $this->d()->table('presupuesto2')->value('anulado'));

        $this->expectException(PresupuestoInvalido::class);
        (new RegistroPresupuesto($this->usuario))->guardar(['custnr' => '0002'], [['item' => 'PEG', 'qty' => 1, 'precio' => 60000]], $presnr);
    }

    public function test_whatsapp_lleva_el_detalle_y_el_celular_internacional(): void
    {
        $presnr = $this->crear([['item' => 'PEG', 'qty' => 2, 'precio' => 60000]], ['pdscto' => 5]);
        $m = (new RegistroPresupuesto)->mensajeWhatsapp($presnr, $this->empresa);

        $this->assertSame('595981123456', $m['telefono']);
        $this->assertStringContainsString('• 2 × PEGAMENTO 25KG: Gs. 120.000', $m['texto']);
        $this->assertStringContainsString('*Total: Gs. 114.000*', $m['texto']);
        $this->assertStringContainsString('Válido hasta el ' . today()->addDays(10)->format('d/m/Y'), $m['texto']);
        $this->assertStringNotContainsString('http', $m['texto']);
    }

    public function test_detalle_y_pdf(): void
    {
        $presnr = $this->crear();
        $nro = $this->d()->table('presupuesto1')->value('nro');

        Livewire::test(ViewPresupuesto::class, ['record' => $nro])
            ->assertSee('PEGAMENTO 25KG')->assertSee('LUIS')->assertSee('Pasar a ventas')
            ->assertSee('Compartir PDF')->assertSee("presupuesto-{$presnr}.pdf");

        $r = $this->get(route('presupuesto.pdf', $presnr));
        $r->assertOk();
        $this->assertSame('application/pdf', $r->headers->get('content-type'));
        $this->assertStringContainsString('inline', (string) $r->headers->get('content-disposition'));
    }

    public function test_pasar_a_ventas_carga_el_pos_y_al_cobrar_queda_vendido(): void
    {
        $presnr = $this->crear([['item' => 'PEG', 'qty' => 2, 'precio' => 62000]]);

        Livewire::withQueryParams(['presupuesto' => $presnr])->test(PosPage::class)
            ->assertSet('presupuestoNr', $presnr)
            ->assertSet('clienteId', '0002')
            ->assertSet('cart.0.qty', 2)
            ->assertSee("Presupuesto {$presnr}")
            ->call('openPaymentModal')                         // sin módulo de caja: guarda directo
            ->assertSet('presupuestoNr', null);

        $this->assertSame(1, (int) $this->d()->table('presupuesto1')->value('cerrado'));
        $this->assertSame(1, $this->d()->table('invo1')->count());
        $this->assertEqualsWithDelta(18, (float) $this->d()->table('itemsdepo')->where('item', 'PEG')->value('qty'), 0.001);
    }

    public function test_un_presupuesto_anulado_no_se_pasa_a_ventas(): void
    {
        $presnr = $this->crear();
        (new RegistroPresupuesto($this->usuario))->anular($presnr);

        Livewire::withQueryParams(['presupuesto' => $presnr])->test(PosPage::class)
            ->assertSet('presupuestoNr', null)
            ->assertSet('cart', []);
    }
}
