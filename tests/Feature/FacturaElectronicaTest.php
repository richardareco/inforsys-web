<?php

namespace Tests\Feature;

use App\Filament\Pages\ConfiguracionesVentasPage;
use App\Filament\Pages\PosPage;
use App\Filament\Resources\FacturaElectronicaResource;
use App\Filament\Resources\FacturaElectronicaResource\Pages\ListFacturasElectronicas;
use App\Models\FacturaConfig;
use App\Models\FacturaElectronica;
use App\Services\Facturacion\EmisionFactura;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\Concerns\BaseDelphiSqlite;
use Tests\TestCase;

/**
 * Ticket o factura electrónica en el POS, con la API de InforSys (factura.inforsyspdv.com) simulada.
 * Numeración: tabla timbrado (fila del establecimiento y punto), secuencia_actual = próximo número.
 */
class FacturaElectronicaTest extends TestCase
{
    use BaseDelphiSqlite, RefreshDatabase;

    private const CDC = '01800695631001002000001522026121012345678901';

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararDelphi();
        $this->prepararEmpresa(['db_name' => config('database.connections.delphi.database'), 'modulo_caja_enabled' => false, 'tipo' => 'catalogo'], ['facturacion' => true]);
        Http::preventStrayRequests();

        $s = Schema::connection('delphi');
        $s->table('invo1', function ($t) {
            $t->string('cdc', 100)->nullable();
            $t->tinyInteger('estado_fac')->nullable();
            $t->tinyInteger('imp_factura')->nullable();
            $t->decimal('grabada5', 14, 4)->default(0);
            $t->decimal('grabada10', 14, 4)->default(0);
            $t->date('fecha_fac')->nullable();
            $t->string('Respuesta_codigo', 40)->nullable();
            $t->string('Respuesta_mensage', 100)->nullable();
        });
        $s->table('cliente', function ($t) {
            foreach (['ruc_dv', 'shortname', 'identidad', 'numero_casa'] as $c) {
                $t->string($c, 50)->nullable();
            }
            foreach (['departamento', 'distrito', 'cod_ciudad'] as $c) {
                $t->integer($c)->nullable();
            }
        });
        $s->table('personal', fn ($t) => $t->string('identidad', 20)->nullable());
        $s->create('timbrado', function ($t) {
            $t->increments('nro');
            foreach (['timbrado', 'nro_sucursal', 'nro_expedicion'] as $c) {
                $t->string($c, 20)->nullable();
            }
            $t->integer('secuencia_actual')->nullable();
        });
        $s->create('factura1', function ($t) {
            $t->increments('nro');
            foreach (['invnr', 'custnr', 'nro_factura', 'Moneda', 'custname', 'ruc'] as $c) {
                $t->string($c, 60)->nullable();
            }
            foreach (['total', 'total_iva10', 'total_iva5'] as $c) {
                $t->decimal($c, 14, 4)->default(0);
            }
            $t->date('fecha')->nullable();
            $t->integer('cod_timbrado')->nullable();
        });

        $d = DB::connection('delphi');
        $d->table('timbrado')->insert(['timbrado' => '18178460', 'nro_sucursal' => '001', 'nro_expedicion' => '002', 'secuencia_actual' => 15]);
        $d->table('cliente')->insert([
            ['custnr' => '0100', 'custname' => 'EMPRESA CLIENTE S.A.', 'ruc' => '80016875-5', 'email' => 'Compras@Cliente.com.py', 'telef1' => '0981123456'],
            ['custnr' => '0101', 'custname' => 'JUAN SIN RUC', 'ruc' => '3227783', 'email' => null, 'telef1' => null],
            ['custnr' => '0102', 'custname' => 'MARIA DV APARTE', 'ruc' => '1434705', 'email' => null, 'telef1' => null],
        ]);
        $d->table('cliente')->where('custnr', '0102')->update(['ruc_dv' => '9']);
        $d->table('personal')->where('pernr', '001')->update(['identidad' => '4.567.890']);

        $this->producto('P10', ['descr' => 'BASE FLUIDA', 'precio3' => 110000, 'iva' => 10], 20);
        $this->producto('P05', ['descr' => 'LIBRO', 'precio3' => 27500, 'iva' => 5], 20);
        $this->producto('P00', ['descr' => 'EXENTO', 'precio3' => 5000, 'iva' => 0], 20);

        FacturaConfig::create(['empresa_id' => $this->empresa->id, 'habilitada' => true, 'empresa_api' => 'demo-sa',
            'api_key' => 'api_key_secreta', 'establecimiento' => '001', 'punto' => '002', 'formato_kude' => '80mm']);
    }

    private function d()
    {
        return DB::connection('delphi');
    }

    private function apiOk(): void
    {
        Http::fake([
            'factura.inforsyspdv.com/api/demo-sa/lote/create' => Http::response(['success' => true, 'result' => ['loteId' => 9,
                'deList' => [['cdc' => self::CDC, 'numero' => '001-002-0000015', 'fechaEmision' => '2026-12-10T09:00:00', 'fechaFirma' => '2026-12-10T09:00:01']]]], 201),
        ]);
    }

    /** POS con un cliente elegido y productos en el carrito. */
    private function pos(string $custnr, array $items = ['P10' => 1, 'P05' => 2])
    {
        $t = Livewire::test(PosPage::class)->set('clienteId', $custnr);
        foreach ($items as $item => $qty) {
            $t->call('agregarDesdeFicha', $item, $qty);
        }

        return $t;
    }

    // ───────────── Ticket o factura ─────────────

    public function test_con_cliente_con_ruc_pasa_a_factura_y_sin_ruc_vuelve_a_ticket(): void
    {
        $t = Livewire::test(PosPage::class)->assertSet('comprobante', 'ticket')->assertSee('Comprobante');

        $t->set('clienteId', '0100')->assertSet('comprobante', 'factura');
        $t->set('clienteId', '0101')->assertSet('comprobante', 'ticket');
        $t->set('clienteId', '0102')->assertSet('comprobante', 'factura');    // RUC sin DV + DV aparte, como en Delphi

        $t->call('elegirComprobante', 'ticket')->assertSet('comprobante', 'ticket');   // a mano se respeta
    }

    public function test_sin_configuracion_no_aparece_la_opcion(): void
    {
        FacturaConfig::query()->update(['habilitada' => false]);

        Livewire::test(PosPage::class)->set('clienteId', '0100')->assertSet('comprobante', 'ticket')->assertDontSee('Comprobante');
    }

    public function test_factura_exige_ruc_valido_y_no_registra_la_venta(): void
    {
        $this->pos('0101')->call('elegirComprobante', 'factura')->call('openPaymentModal')
            ->assertNotified('No se puede hacer factura');

        $this->assertSame(0, $this->d()->table('invo1')->count());
        Http::assertNothingSent();
    }

    public function test_factura_no_admite_productos_exentos(): void
    {
        $this->pos('0100', ['P00' => 1])->call('openPaymentModal')->assertNotified('No se puede hacer factura');

        $this->assertSame(0, $this->d()->table('invo1')->count());
    }

    // ───────────── Emisión ─────────────

    public function test_emite_la_factura_con_el_contrato_de_la_api_y_deja_la_venta_como_delphi(): void
    {
        $this->apiOk();

        $this->pos('0100')->call('openPaymentModal')->assertSet('lastFactura.numero', '001-002-0000015');

        Http::assertSent(function (Request $r) {
            if ($r->url() !== 'https://factura.inforsyspdv.com/api/demo-sa/lote/create') {
                return false;
            }
            $doc = $r->data()[0];
            $this->assertSame('Bearer api_key_secreta', $r->header('Authorization')[0]);
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{8,128}$/', $r->header('Idempotency-Key')[0]);
            $this->assertSame(['001', '002', '0000015', 1, 1, 1, 'PYG'], [$doc['establecimiento'], $doc['punto'], $doc['numero'], $doc['tipoEmision'], $doc['tipoTransaccion'], $doc['tipoImpuesto'], $doc['moneda']]);
            $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d$/', $doc['fecha']);
            $this->assertSame(['contribuyente' => true, 'ruc' => '80016875-5', 'razonSocial' => 'EMPRESA CLIENTE S.A.', 'tipoOperacion' => 1,
                'tipoContribuyente' => 2, 'pais' => 'PRY', 'paisDescripcion' => 'Paraguay', 'codigo' => '0100', 'email' => 'compras@cliente.com.py', 'celular' => '0981123456'], $doc['cliente']);
            $this->assertSame([['tipo' => 1, 'monto' => '165000', 'moneda' => 'PYG']], $doc['condicion']['entregas']);
            $this->assertSame([110000, 27500], array_column($doc['items'], 'precioUnitario'));
            $this->assertSame([10, 5], array_column($doc['items'], 'iva'));
            $this->assertSame(['documentoTipo' => 1, 'documentoNumero' => '4567890', 'nombre' => 'Vendedora', 'cargo' => 'Vendedor'], $doc['usuario']);

            return true;
        });

        $v = $this->d()->table('invo1')->first();
        $this->assertSame(['001-002-0000015', self::CDC, 1, 1, 27500.0 * 2, 110000.0], [$v->nro_factura, $v->cdc, (int) $v->estado_fac, (int) $v->imp_factura, (float) $v->grabada5, (float) $v->grabada10]);
        $this->assertSame(16, (int) $this->d()->table('timbrado')->value('secuencia_actual'));
        $f1 = $this->d()->table('factura1')->first();
        $this->assertSame(['001-002-0000015', 165000.0, 110000.0, 55000.0, '80016875-5', 1], [$f1->nro_factura, (float) $f1->total, (float) $f1->total_iva10, (float) $f1->total_iva5, $f1->ruc, (int) $f1->cod_timbrado]);
        $this->assertSame('RECEIVED', FacturaElectronica::first()->estado);
    }

    public function test_si_el_numero_ya_existe_en_la_api_usa_el_siguiente(): void
    {
        $this->d()->table('invo1')->insert(['invnr' => '0000900', 'nro_factura' => '001-002-0000015']);   // ya usado por Delphi
        Http::fake([
            '*/lote/create' => Http::sequence()
                ->push(['success' => false, 'code' => 'DOCUMENT_EXISTS', 'message' => 'Numeración ya registrada'], 409)
                ->push(['success' => true, 'result' => ['deList' => [['cdc' => self::CDC, 'numero' => '001-002-0000017']]]], 201),
        ]);

        $this->pos('0100')->call('openPaymentModal');

        $enviados = Http::recorded()->map(fn ($p) => $p[0]->data()[0]['numero'])->all();
        $this->assertSame(['0000016', '0000017'], $enviados);       // 15 lo saltea porque ya está en invo1
        $this->assertSame(18, (int) $this->d()->table('timbrado')->value('secuencia_actual'));
        $this->assertSame('001-002-0000017', FacturaElectronica::first()->numero);
    }

    public function test_si_la_api_la_rechaza_la_venta_queda_y_el_numero_se_libera(): void
    {
        Http::fake(['*/lote/create' => Http::response(['success' => false, 'code' => 'JSON_INVALID',
            'issues' => [['path' => [0, 'cliente', 'ruc'], 'message' => 'RUC inválido']], 'requestId' => 'req-1'], 422)]);

        $this->pos('0100')->call('openPaymentModal')->assertNotified('Venta registrada, pero la factura fue rechazada');

        $this->assertSame(1, $this->d()->table('invo1')->count());
        $this->assertNull($this->d()->table('invo1')->value('nro_factura'));
        $this->assertSame(15, (int) $this->d()->table('timbrado')->value('secuencia_actual'));
        $f = FacturaElectronica::first();
        $this->assertSame(['ERROR', null], [$f->estado, $f->numero]);
        $this->assertStringContainsString('RUC inválido', $f->respuesta_mensaje);
    }

    public function test_sin_respuesta_queda_sin_confirmar_y_se_reenvia_igual(): void
    {
        Http::fake(['*/lote/create' => Http::sequence()
            ->pushFailedConnection()
            ->push(['success' => true, 'result' => ['deList' => [['cdc' => self::CDC, 'numero' => '001-002-0000015']]]], 200)]);

        $this->pos('0100')->call('openPaymentModal');
        $f = FacturaElectronica::first();
        $this->assertSame(['SIN_CONFIRMAR', '001-002-0000015'], [$f->estado, $f->numero]);

        $this->travel(2)->minutes();
        $this->artisan('facturas:estado')->assertSuccessful();

        $cuerpos = Http::recorded()->map(fn ($p) => $p[0]->body())->all();
        $this->assertCount(2, $cuerpos);
        $this->assertSame($cuerpos[0], $cuerpos[1]);                 // el mismo JSON (misma fecha y número)
        $this->assertSame('RECEIVED', $f->fresh()->estado);
        $this->assertSame(16, (int) $this->d()->table('timbrado')->value('secuencia_actual'));
    }

    public function test_el_comando_actualiza_el_estado_de_sifen(): void
    {
        $this->apiOk();
        $this->pos('0100')->call('openPaymentModal');
        Http::fake(['*/de/estado' => Http::response(['success' => true, 'deList' => [['cdc' => self::CDC, 'numero' => '001-002-0000015',
            'situacion' => 2, 'respuesta_codigo' => '0260', 'respuesta_mensaje' => 'Autorización del DE satisfactoria', 'estado' => 'APPROVED']]])]);

        $this->artisan('facturas:estado')->assertSuccessful();

        $f = FacturaElectronica::first();
        $this->assertSame(['APPROVED', '0260'], [$f->estado, $f->respuesta_codigo]);
        $this->assertNotNull($f->aprobada_at);
        $v = $this->d()->table('invo1')->first();
        $this->assertSame([2, '0260'], [(int) $v->estado_fac, $v->Respuesta_codigo]);
    }

    public function test_el_pdf_se_pide_desde_el_servidor(): void
    {
        $this->apiOk();
        $this->pos('0100')->call('openPaymentModal');
        Http::fake(['*/kude*' => Http::response('%PDF-1.4 factura', 200, ['Content-Type' => 'application/pdf'])]);

        $this->get(route('factura.kude', FacturaElectronica::first()))->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')->assertSee('%PDF-1.4', false);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/de/' . self::CDC . '/kude?formato=80mm'));
    }

    public function test_el_panel_lista_y_reintenta(): void
    {
        Http::fake(['*/lote/create' => Http::sequence()
            ->push(['success' => false, 'code' => 'JSON_INVALID', 'issues' => []], 422)
            ->push(['success' => true, 'result' => ['deList' => [['cdc' => self::CDC, 'numero' => '001-002-0000015']]]], 201)]);
        $this->pos('0100')->call('openPaymentModal');
        $f = FacturaElectronica::first();

        $this->get(FacturaElectronicaResource::getUrl('index'))->assertOk()->assertSee('EMPRESA CLIENTE S.A.');
        Livewire::test(ListFacturasElectronicas::class)->callTableAction('reintentar', $f->id);

        $this->assertSame(['RECEIVED', '001-002-0000015'], [$f->fresh()->estado, $f->fresh()->numero]);
    }

    // ───────────── Configuración ─────────────

    public function test_la_configuracion_guarda_la_clave_cifrada_y_prueba_la_conexion(): void
    {
        FacturaConfig::query()->delete();
        $this->usuario->forceFill(['accesos' => array_merge((array) $this->usuario->accesos, ['configuraciones' => true])])->save();
        Http::fake(['*/test' => Http::response(['success' => true, 'message' => 'API activa', 'tenant' => 'demo-sa', 'environment' => 'test'])]);

        Livewire::test(ConfiguracionesVentasPage::class)
            ->set('data.fe_habilitada', true)->set('data.fe_empresa_api', 'demo-sa')->set('data.fe_api_key', 'api_key_nueva')
            ->set('data.fe_establecimiento', '001')->set('data.fe_punto', '002')
            ->call('save')->assertHasNoErrors()
            ->call('probarFactura', 'demo-sa', '')->assertNotified('Conexión correcta');

        $c = FacturaConfig::first();
        $this->assertSame(['demo-sa', 'api_key_nueva', '002'], [$c->empresa_api, $c->api_key, $c->punto]);
        $this->assertStringNotContainsString('api_key_nueva', (string) DB::table('factura_config')->value('api_key'));
    }

    // ───────────── Alta de cliente en el POS ─────────────

    public function test_el_alta_de_cliente_del_pos_consulta_el_ruc_en_la_set(): void
    {
        $this->empresa->update(['consulta_ruc' => true]);
        $this->usuario->unsetRelation('empresa');
        Http::fake(['turuc.com.py/*' => Http::response(['data' => ['razonSocial' => 'COMERCIAL NUEVA SA', 'ruc' => '80065486-2', 'estado' => 'ACTIVO']])]);

        Livewire::test(PosPage::class)->call('openNewClienteModal')
            ->set('newClienteRuc', '800654862')->call('consultarRucCliente')
            ->assertSet('newClienteRuc', '80065486-2')->assertSet('newClienteName', 'COMERCIAL NUEVA SA');
    }

    public function test_el_alta_de_cliente_del_pos_avisa_si_el_ruc_ya_existe(): void
    {
        $this->empresa->update(['consulta_ruc' => true]);
        $this->usuario->unsetRelation('empresa');

        Livewire::test(PosPage::class)->call('openNewClienteModal')
            ->set('newClienteRuc', '80016875-5')->call('consultarRucCliente')
            ->assertNotified('Ese cliente ya está registrado');
        Http::assertNothingSent();
    }

    public function test_rucde_lee_los_formatos_de_delphi(): void
    {
        $this->assertSame('80016875-5', EmisionFactura::rucDe((object) ['ruc' => '80016875-5']));
        $this->assertSame('1434705-9', EmisionFactura::rucDe((object) ['ruc' => '1434705', 'ruc_dv' => '9']));
        $this->assertNull(EmisionFactura::rucDe((object) ['ruc' => '3227783', 'ruc_dv' => null]));
        $this->assertNull(EmisionFactura::rucDe((object) ['ruc' => '80016875-4']));
    }

    public function test_la_factura_se_comparte_como_pdf(): void
    {
        $this->apiOk();
        $this->pos('0100')->call('openPaymentModal');
        $f = FacturaElectronica::first();

        Livewire::test(ListFacturasElectronicas::class)
            ->assertTableActionVisible('compartir', $f)
            ->assertSee('Compartir PDF')
            ->assertSeeHtml('window.compartirPdf(')
            ->assertSee('factura-' . $f->numero . '.pdf')
            ->assertSee('595981123456', false);   // celular del cliente para WhatsApp desde la PC
    }
}
