<?php

namespace Tests\Feature;

use App\Filament\Pages\NuevaCompraPage;
use App\Filament\Resources\ClienteResource;
use App\Filament\Resources\ClienteResource\Pages\CreateCliente;
use App\Filament\Resources\ClienteResource\Pages\EditCliente;
use App\Filament\Resources\ClienteResource\Pages\ListClientes;
use App\Filament\Resources\ProveedorResource;
use App\Filament\Resources\ProveedorResource\Pages\CreateProveedor;
use App\Filament\Resources\ProveedorResource\Pages\EditProveedor;
use App\Filament\Resources\ProveedorResource\Pages\ListProveedores;
use App\Models\Cliente;
use App\Models\Proveedor;
use App\Models\User;
use App\Services\Terceros\ConsultaRuc;
use App\Services\Terceros\Documento;
use App\Support\Ruc;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\Concerns\BaseDelphiSqlite;
use Tests\TestCase;

class ClientesProveedoresTest extends TestCase
{
    use BaseDelphiSqlite, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararDelphi();
        $this->prepararEmpresa(['db_name' => config('database.connections.delphi.database')], ['clientes' => true, 'proveedores' => true, 'compras' => true]);
        Http::preventStrayRequests();

        $s = Schema::connection('delphi');
        $s->table('cliente', function ($t) {
            foreach (['shortname', 'contacto', 'identidad', 'numero_casa', 'barrio', 'ciudad', 'pais', 'cod_pais', 'pernr', 'mod_user', 'ruc_dv', 'defprecio'] as $c) {
                $t->string($c, 80)->nullable();
            }
            foreach (['departamento', 'distrito', 'cod_ciudad', 'contribuyente', 'tipo_documento', 'tipo_contribuyente', 'tipo_operacion', 'plazo_credito'] as $c) {
                $t->integer($c)->nullable();
            }
            $t->tinyInteger('activo')->default(1);
            $t->decimal('limite_credito', 14, 4)->default(0);
            $t->decimal('deuda', 14, 4)->default(0);
            $t->decimal('saldo', 14, 4)->default(0);
            $t->date('fecha')->nullable();
            $t->date('fecha_ultmov')->nullable();
            $t->date('fecha_nacimiento')->nullable();
            $t->text('obs')->nullable();
        });
        $s->create('proveedor', function ($t) {
            $t->increments('nro');
            foreach (['suppnr', 'suppname', 'shortname', 'contacto', 'ruc', 'identidad', 'telef1', 'celular1', 'email', 'website', 'addr', 'ciudad', 'pais', 'mod_user'] as $c) {
                $t->string($c, 80)->nullable();
            }
            $t->smallInteger('plazo_credito')->default(0);
            $t->decimal('limite_credito', 14, 4)->default(0);
            $t->decimal('deuda', 14, 4)->default(0);
            $t->tinyInteger('activo')->default(1);
            $t->text('obs')->nullable();
        });
        $s->create('compra1', function ($t) {
            $t->increments('nro');
            $t->string('suppnr', 6)->nullable();
            $t->tinyInteger('anulado')->default(0);
        });
        $s->create('departamentos', function ($t) {
            $t->increments('Nro');
            $t->integer('Cod_Departamento');
            $t->string('Descripcion', 60);
        });
        $s->create('distritos', function ($t) {
            $t->increments('nro');
            $t->integer('cod_distrito');
            $t->integer('cod_departamento');
            $t->string('Descripcion', 60);
        });
        $s->create('ciudad', function ($t) {
            $t->increments('nro');
            $t->integer('cod_ciudad');
            $t->integer('Cod_distrito');
            $t->string('descripcion', 60);
        });
        $d = DB::connection('delphi');
        $d->table('departamentos')->insert(['Cod_Departamento' => 11, 'Descripcion' => 'CENTRAL']);
        $d->table('distritos')->insert(['cod_distrito' => 149, 'cod_departamento' => 11, 'Descripcion' => 'LUQUE']);
        $d->table('ciudad')->insert(['cod_ciudad' => 3521, 'Cod_distrito' => 149, 'descripcion' => 'LUQUE']);
    }

    private function d()
    {
        return DB::connection('delphi');
    }

    // ───────────── RUC ─────────────

    public function test_valida_y_normaliza_el_ruc_de_paraguay(): void
    {
        $this->assertSame('80016875-5', Ruc::normalizar('80016875-5'));
        $this->assertSame('80016875-5', Ruc::normalizar('800168755'));
        $this->assertSame('80016875-5', Ruc::normalizar(' 80.016.875-5 '));
        $this->assertSame('1434705-9', Ruc::normalizar('1434705-9'));
        $this->assertNull(Ruc::normalizar('80016875-4'));
        $this->assertNull(Ruc::normalizar('123-4'));
        $this->assertTrue(Ruc::esJuridica('80016875-5'));
        $this->assertFalse(Ruc::esJuridica('1434705-9'));
    }

    public function test_lee_los_documentos_como_los_guarda_delphi(): void
    {
        $this->assertSame(['ruc', '3928254-6'], Documento::leer(['ruc' => '3928254-6']));
        $this->assertSame(['ruc', '3617463-7'], Documento::leer(['ruc' => '3617463', 'ruc_dv' => '7']));
        $this->assertSame(['ci', '3227783'], Documento::leer(['ruc' => '3227783', 'ruc_dv' => null]));
        $this->assertSame(['ci', '123456'], Documento::leer(['ruc' => '123456-']));
        $this->assertSame(['pasaporte', 'AB123'], Documento::leer(['ruc' => 'AB123', 'identidad' => 'AB123', 'tipo_documento' => 2]));
    }

    // ───────────── Clientes ─────────────

    public function test_registra_un_cliente_con_ruc_y_datos_de_factura_electronica(): void
    {
        Livewire::test(CreateCliente::class)
            ->fillForm([
                'tipo_doc' => 'ruc', 'documento' => '800168755', 'custname' => 'berkemeyer attorneys', 'telef1' => '0981 123 456',
                'email' => 'Info@Empresa.COM.PY', 'addr' => 'Calle 1', 'departamento' => 11, 'distrito' => 149, 'cod_ciudad' => 3521,
                'defprecio' => '2', 'plazo_credito' => 30, 'limite_credito' => 5000000,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $c = $this->d()->table('cliente')->where('custname', 'BERKEMEYER ATTORNEYS')->first();
        $this->assertSame(['80016875-5', '5', 1, 1, 2, 'info@empresa.com.py', 11, 149, 3521, 'LUQUE', '2', 30, 'PRY'],
            [$c->ruc, $c->ruc_dv, (int) $c->contribuyente, (int) $c->tipo_documento, (int) $c->tipo_contribuyente, $c->email,
                (int) $c->departamento, (int) $c->distrito, (int) $c->cod_ciudad, $c->ciudad, $c->defprecio, (int) $c->plazo_credito, $c->cod_pais]);
        $this->assertSame('0002', $c->custnr);        // nro siguiente con 4 dígitos, como el trigger de Delphi
    }

    public function test_cliente_con_cedula_queda_como_no_contribuyente(): void
    {
        Livewire::test(CreateCliente::class)
            ->fillForm(['tipo_doc' => 'ci', 'documento' => '3.227.783', 'custname' => 'Juan Pérez'])
            ->call('create')->assertHasNoFormErrors();

        $c = $this->d()->table('cliente')->where('custname', 'JUAN PÉREZ')->first();
        $this->assertSame(['3227783', '3227783', 0, 1, 2], [$c->ruc, $c->identidad, (int) $c->contribuyente, (int) $c->tipo_documento, (int) $c->tipo_operacion]);
    }

    public function test_un_ruc_con_guion_en_tipo_cedula_se_guarda_como_ruc(): void
    {
        Livewire::test(CreateCliente::class)
            ->fillForm(['tipo_doc' => 'ci', 'documento' => '1434705-9', 'custname' => 'Serafina'])
            ->call('create')->assertHasNoFormErrors();

        $this->assertSame(1, (int) $this->d()->table('cliente')->where('ruc', '1434705-9')->value('contribuyente'));
    }

    public function test_rechaza_ruc_con_digito_verificador_malo_correo_invalido_y_duplicados(): void
    {
        Livewire::test(CreateCliente::class)
            ->fillForm(['tipo_doc' => 'ruc', 'documento' => '80016875-4', 'custname' => 'X', 'email' => 'no-es-correo'])
            ->call('create')
            ->assertHasFormErrors(['documento', 'email']);

        $this->d()->table('cliente')->insert(['custnr' => '0099', 'custname' => 'YA EXISTE', 'ruc' => '80016875']);   // sin DV, como en Delphi
        Livewire::test(CreateCliente::class)
            ->fillForm(['tipo_doc' => 'ruc', 'documento' => '80016875-5', 'custname' => 'OTRO'])
            ->call('create')
            ->assertHasFormErrors(['documento']);

        $this->assertSame(0, $this->d()->table('cliente')->where('custname', 'OTRO')->count());
    }

    public function test_sin_documento_y_telefono_y_correo_opcionales(): void
    {
        Livewire::test(CreateCliente::class)
            ->fillForm(['tipo_doc' => 'sin', 'custname' => 'Cliente sin doc'])
            ->call('create')->assertHasNoFormErrors();

        $c = $this->d()->table('cliente')->where('custname', 'CLIENTE SIN DOC')->first();
        $this->assertSame([null, null, 5], [$c->ruc, $c->email, (int) $c->tipo_documento]);
    }

    public function test_edita_un_cliente_viejo_sin_tocar_saldo_ni_exigir_cambiar_el_documento(): void
    {
        // dos clientes con el mismo documento (pasa en las bases viejas): editar uno no debe trabarse por el duplicado
        $this->d()->table('cliente')->insert([
            ['custnr' => '0405', 'custname' => 'MARIA', 'ruc' => '3617463', 'ruc_dv' => '7', 'deuda' => 150000, 'telef1' => '0981111222'],
            ['custnr' => '0406', 'custname' => 'MARIA BIS', 'ruc' => '3617463-7', 'ruc_dv' => '7', 'deuda' => 0, 'telef1' => null],
        ]);
        $nro = $this->d()->table('cliente')->where('custnr', '0406')->value('nro');

        Livewire::test(EditCliente::class, ['record' => $nro])
            ->assertFormSet(['tipo_doc' => 'ruc', 'documento' => '3617463-7'])
            ->fillForm(['telef1' => '0991 000 111'])
            ->call('save')->assertHasNoFormErrors();

        $c = $this->d()->table('cliente')->where('custnr', '0406')->first();
        $this->assertSame(['0991 000 111', '3617463-7'], [$c->telef1, $c->ruc]);
        $this->assertSame(150000.0, (float) $this->d()->table('cliente')->where('custnr', '0405')->value('deuda'));
    }

    public function test_busca_clientes_por_nombre_ruc_y_telefono(): void
    {
        $this->d()->table('cliente')->insert([
            ['custnr' => '0010', 'custname' => 'AYALA DE ARECO, SERAFINA', 'ruc' => '1434705-9', 'telef1' => '0981 555 444'],
            ['custnr' => '0011', 'custname' => 'GONZALEZ, PEDRO', 'ruc' => '2066171-1', 'telef1' => '0971-222333'],
        ]);
        $q = fn (string $t) => ClienteResource::buscar(Cliente::query(), $t)->pluck('custnr')->all();

        $this->assertSame(['0010'], $q('serafina'));
        $this->assertSame(['0010'], $q('1434705'));
        $this->assertSame(['0010'], $q('14347059'));
        $this->assertSame(['0011'], $q('0971222333'));
        $this->assertSame(['0010'], $q('595981555444'));
    }

    public function test_no_borra_un_cliente_con_ventas_y_si_uno_sin_movimientos(): void
    {
        $this->d()->table('cliente')->insert([['custnr' => '0020', 'custname' => 'CON VENTAS'], ['custnr' => '0021', 'custname' => 'SIN NADA']]);
        $this->d()->table('invo1')->insert(['custnr' => '0020', 'total' => 1000, 'flag' => '4']);
        $con = $this->d()->table('cliente')->where('custnr', '0020')->value('nro');
        $sin = $this->d()->table('cliente')->where('custnr', '0021')->value('nro');

        Livewire::test(ListClientes::class)->callTableAction('delete', $con)->assertNotified('No se puede borrar');
        $this->assertTrue($this->d()->table('cliente')->where('custnr', '0020')->exists());

        Livewire::test(ListClientes::class)->callTableAction('delete', $sin);
        $this->assertFalse($this->d()->table('cliente')->where('custnr', '0021')->exists());

        Livewire::test(ListClientes::class)->callTableAction('activar', $con);
        $this->assertSame(0, (int) $this->d()->table('cliente')->where('custnr', '0020')->value('activo'));
    }

    public function test_el_listado_carga(): void
    {
        $this->d()->table('cliente')->insert(['custnr' => '0030', 'custname' => 'LISTADO SA', 'ruc' => '80016875-5', 'deuda' => 25000]);

        $this->get(ClienteResource::getUrl('index'))->assertOk()->assertSee('LISTADO SA')->assertSee('80016875-5');
        $this->get(ClienteResource::getUrl('create'))->assertOk();
    }

    // ───────────── Consulta del RUC ─────────────

    public function test_la_consulta_del_ruc_trae_la_razon_social_solo_si_la_empresa_la_activo(): void
    {
        Http::fake(['turuc.com.py/*' => Http::response(['data' => ['razonSocial' => 'BERKEMEYER ATTORNEYS & COUNSELORS', 'ruc' => '80016875-5', 'estado' => 'ACTIVO'], 'message' => 'OK'])]);

        Livewire::test(CreateCliente::class)->assertFormComponentActionHidden('documento', 'consultarRuc');

        $this->empresa->update(['consulta_ruc' => true]);
        $this->usuario->refresh();
        Livewire::test(CreateCliente::class)
            ->fillForm(['tipo_doc' => 'ruc', 'documento' => '800168755'])
            ->callFormComponentAction('documento', 'consultarRuc')
            ->assertFormSet(['custname' => 'BERKEMEYER ATTORNEYS & COUNSELORS', 'documento' => '80016875-5']);

        Http::assertSent(fn ($r) => $r->url() === 'https://turuc.com.py/api/contribuyente/80016875-5');
    }

    public function test_un_ruc_inexistente_o_el_servicio_caido_no_bloquea(): void
    {
        Http::fakeSequence('turuc.com.py/*')
            ->push(['data' => null, 'message' => 'No se encontraron registros'], 400)
            ->pushStatus(500);
        $c = new ConsultaRuc;

        $this->assertStringContainsString('no tiene registrado', $c->consultar('80016875-5')['mensaje']);
        $this->assertStringContainsString('No se pudo consultar', $c->consultar('80016875-5')['mensaje']);
        $this->assertFalse($c->consultar('80016875-4')['ok']);       // DV malo: ni sale a internet
        Http::assertSentCount(2);
    }

    // ───────────── Proveedores ─────────────

    public function test_registra_y_edita_un_proveedor(): void
    {
        Livewire::test(CreateProveedor::class)
            ->fillForm(['tipo_doc' => 'ruc', 'documento' => '80016875-5', 'suppname' => 'Distribuidora Sur', 'plazo_credito' => 15,
                'ciudad' => 'Luque', 'email' => 'VENTAS@SUR.COM'])
            ->call('create')->assertHasNoFormErrors();

        $p = Proveedor::where('suppname', 'DISTRIBUIDORA SUR')->firstOrFail();
        $this->assertSame(['001', '80016875-5', 15, 'LUQUE', 'ventas@sur.com', 'Paraguay'], [$p->suppnr, $p->ruc, $p->plazo_credito, $p->ciudad, $p->email, $p->pais]);

        Livewire::test(EditProveedor::class, ['record' => $p->nro])
            ->assertFormSet(['tipo_doc' => 'ruc', 'documento' => '80016875-5'])
            ->fillForm(['contacto' => 'Carlos'])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame('Carlos', $p->fresh()->contacto);

        Livewire::test(CreateProveedor::class)
            ->fillForm(['tipo_doc' => 'ruc', 'documento' => '800168755', 'suppname' => 'Copia'])
            ->call('create')->assertHasFormErrors(['documento']);
    }

    public function test_no_borra_un_proveedor_con_compras(): void
    {
        $this->d()->table('proveedor')->insert([['suppnr' => '001', 'suppname' => 'CON COMPRAS'], ['suppnr' => '002', 'suppname' => 'NUEVO']]);
        $this->d()->table('compra1')->insert(['suppnr' => '001']);

        Livewire::test(ListProveedores::class)->callTableAction('delete', Proveedor::where('suppnr', '001')->value('nro'))->assertNotified('No se puede borrar');
        Livewire::test(ListProveedores::class)->callTableAction('delete', Proveedor::where('suppnr', '002')->value('nro'));

        $this->assertSame(['001'], Proveedor::pluck('suppnr')->all());
        $this->get(ProveedorResource::getUrl('index'))->assertOk()->assertSee('CON COMPRAS');
    }

    public function test_codigo_de_proveedor_salta_los_usados(): void
    {
        $this->d()->table('proveedor')->insert([['suppnr' => '002', 'suppname' => 'A']]);   // nro 1, pero el 002 ya existe

        $this->assertSame('003', (new \App\Services\Terceros\RegistroProveedor)->siguienteCodigo());
    }

    // ───────────── Accesos ─────────────

    public function test_sin_el_acceso_no_entra(): void
    {
        $v = User::create(['name' => 'V', 'email' => 'v@test.com', 'password' => bcrypt('x'), 'empresa_id' => $this->empresa->id,
            'role' => 'vendedor', 'accesos' => ['ventas' => true]]);
        $this->actingAs($v);

        $this->get(ClienteResource::getUrl('index'))->assertForbidden();
        $this->get(ProveedorResource::getUrl('index'))->assertForbidden();
    }
}
