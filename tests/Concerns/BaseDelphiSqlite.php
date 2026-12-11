<?php

namespace Tests\Concerns;

use App\Models\Empresa;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * La base Delphi de cada cliente es MySQL externa: en los tests se reemplaza por una SQLite en memoria (nueva en cada
 * test, con nombre propio para que no se mezcle el caché de "¿existe items_ficha?") con las tablas que usa el POS.
 */
trait BaseDelphiSqlite
{
    protected Empresa $empresa;
    protected User $usuario;
    private ?\PDO $delphiVivo = null;

    protected function prepararDelphi(bool $conFicha = true): void
    {
        config(['database.connections.delphi' => [
            'driver' => 'sqlite', 'database' => 'file:t' . uniqid() . '?mode=memory&cache=shared', 'prefix' => '', 'foreign_key_constraints' => false,
        ]]);
        DB::purge('delphi');

        // Una conexión aparte mantiene viva la base en memoria aunque la de Laravel se cierre y se vuelva a abrir
        // (el middleware SetDelphiConnection purga la conexión en cada pedido HTTP)
        $this->delphiVivo = new \PDO('sqlite:' . config('database.connections.delphi.database'));

        // SQLite no trae CONCAT_WS (lo usa el buscador del POS)
        DB::connection('delphi')->getPdo()->sqliteCreateFunction(
            'CONCAT_WS',
            fn ($sep, ...$partes) => implode($sep, array_filter($partes, fn ($p) => $p !== null)),
            -1
        );

        $s = Schema::connection('delphi');
        $s->create('items', function ($t) {
            $t->increments('nro');
            $t->string('item', 20)->unique();
            $t->string('scode', 20)->nullable();
            $t->string('scode1', 20)->nullable();
            $t->string('descr', 100)->nullable();
            $t->string('descr1', 85)->nullable();
            $t->string('marnr', 4)->nullable();
            $t->string('grupnr', 15)->nullable();
            $t->decimal('costo', 14, 4)->nullable()->default(0);
            $t->decimal('acosto', 14, 4)->nullable()->default(0);
            $t->decimal('precio1', 14, 4)->nullable()->default(0);
            $t->decimal('precio2', 14, 4)->nullable()->default(0);
            $t->decimal('precio3', 14, 4)->nullable()->default(0);
            $t->decimal('stock', 11, 4)->default(0);
            $t->string('unit', 10)->nullable();
            $t->tinyInteger('iva')->nullable()->default(0);   // como en Delphi: 0 exenta, 5 o 10
            $t->decimal('pack', 11, 4)->nullable()->default(1);   // metros por caja en los productos por metro
        });
        $s->create('itemsdepo', function ($t) {
            $t->increments('nro');
            $t->string('depo', 4);
            $t->string('item', 20);
            $t->decimal('qty', 11, 3)->default(0);
        });
        $s->create('itemsimage', function ($t) {
            $t->increments('nro');
            $t->string('item', 20);
            $t->binary('image')->nullable();
        });
        $s->create('grupo', function ($t) {
            $t->increments('nro');
            $t->string('grupnr', 15);
            $t->string('descr', 60)->nullable();
        });
        $s->create('marca', function ($t) {
            $t->increments('nro');
            $t->string('marnr', 4);
            $t->string('descr', 60)->nullable();
        });
        $s->create('deposito', function ($t) {
            $t->increments('nro');
            $t->string('deponr', 4);
            $t->string('depo_nombre', 60)->nullable();
        });
        $s->create('cliente', function ($t) {
            $t->increments('nro');
            $t->string('custnr', 20);
            $t->string('custname', 100)->nullable();
            $t->string('ruc', 20)->nullable();
            $t->string('email', 100)->nullable();
            $t->string('addr', 100)->nullable();
            foreach (['telef1', 'telef2', 'telef3', 'celular1', 'celular2'] as $col) {
                $t->string($col, 30)->nullable();
            }
        });
        $s->create('personal', function ($t) {
            $t->increments('nro');
            $t->string('pernr', 6);
            $t->string('pername', 60)->nullable();
        });

        $s->create('invo1', function ($t) {
            $t->increments('nro');
            $t->string('invnr', 20)->nullable();
            $t->string('pernr', 6)->nullable();
            $t->string('custnr', 20)->nullable();
            $t->string('cajanr', 20)->nullable();
            $t->date('fecha')->nullable();
            $t->string('hora', 8)->nullable();
            $t->decimal('total', 14, 4)->default(0);
            $t->decimal('ctotal', 14, 4)->default(0);
            $t->decimal('saldo', 14, 4)->default(0);
            $t->decimal('acredito', 14, 4)->default(0);
            $t->string('flag', 1)->nullable();
            $t->decimal('totalv', 14, 4)->default(0);
            $t->string('depo', 4)->nullable();
            $t->string('sta_num', 3)->nullable();
            $t->integer('sucursal_id')->nullable();
            $t->string('nro_factura', 20)->nullable();
        });
        $s->create('invo2', function ($t) {
            $t->increments('nro');
            $t->string('invnr', 20)->nullable();
            $t->string('item', 20)->nullable();
            $t->string('descr', 120)->nullable();
            $t->decimal('qty', 12, 3)->default(0);
            $t->decimal('precio', 14, 4)->default(0);
            $t->string('flag', 1)->nullable();
            $t->date('fecha')->nullable();
            $t->string('depo', 4)->nullable();
            $t->decimal('costo', 14, 4)->default(0);
        });
        $s->create('cajareg', function ($t) {
            $t->increments('nro');
            $t->string('cajanr', 20)->nullable();
            $t->date('fecha')->nullable();
            $t->decimal('totalus', 14, 4)->default(0);
            $t->decimal('total', 14, 4)->default(0);
            $t->decimal('paygs', 14, 4)->default(0);
            $t->decimal('paytr', 14, 4)->default(0);
            $t->decimal('paytj', 14, 4)->default(0);
            $t->decimal('paycq', 14, 4)->default(0);
            $t->decimal('payot', 14, 4)->default(0);
            $t->boolean('es_devolucion')->default(0);
            $t->decimal('ctotal', 14, 4)->default(0);
            $t->string('sta_num', 3)->nullable();
            $t->string('op', 4)->nullable();
            $t->integer('flag')->nullable();
            $t->string('tipo_moneda', 4)->nullable();
        });
        // En MySQL el invnr de la venta y el cajanr del cobro los genera un trigger: se imita aquí
        $s->getConnection()->unprepared("CREATE TRIGGER invo1_invnr AFTER INSERT ON invo1 WHEN NEW.invnr IS NULL BEGIN UPDATE invo1 SET invnr = printf('%07d', NEW.nro) WHERE nro = NEW.nro; END");
        $s->getConnection()->unprepared("CREATE TRIGGER cajareg_cajanr AFTER INSERT ON cajareg BEGIN UPDATE cajareg SET cajanr = printf('%012d', NEW.nro) WHERE nro = NEW.nro; END");

        if ($conFicha) {
            $s->create('items_ficha', function ($t) {
                $t->increments('nro');
                $t->string('item', 20)->unique();
                $t->string('marca', 80)->nullable();
                $t->string('contenido', 40)->nullable();
                $t->text('descripcion')->nullable();
                $t->text('beneficios')->nullable();
                $t->text('modo_uso')->nullable();
                $t->text('ingredientes')->nullable();
                $t->string('tipo_piel', 100)->nullable();
                $t->text('tonos')->nullable();
                $t->text('advertencias')->nullable();
                $t->boolean('destacado')->default(0);
                $t->dateTime('mod_fecha')->nullable();
            });
        }

        $d = DB::connection('delphi');
        $d->table('deposito')->insert(['deponr' => 'D01', 'depo_nombre' => 'Principal']);
        $d->table('cliente')->insert(['custnr' => '0001', 'custname' => 'OCASIONAL']);
        $d->table('personal')->insert(['pernr' => '001', 'pername' => 'Vendedora']);
        $d->table('grupo')->insert([['grupnr' => 'MK', 'descr' => 'Maquillaje'], ['grupnr' => 'CP', 'descr' => 'Cuidado de la piel']]);
    }

    /** Empresa + usuario administrador con acceso a ventas y productos, logueado. */
    protected function prepararEmpresa(array $empresa = [], array $accesos = []): void
    {
        $this->empresa = Empresa::create(array_merge(['nombre' => 'Boutique Test', 'db_name' => 'db_test'], $empresa));
        $this->usuario = User::create([
            'name' => 'Admin', 'email' => 'admin' . uniqid() . '@test.com', 'password' => bcrypt('x'), 'empresa_id' => $this->empresa->id,
            'role' => 'administrador', 'accesos' => array_merge(['ventas' => true, 'productos' => true, 'configuraciones' => true], $accesos),
        ]);
        $this->actingAs($this->usuario);
    }

    protected function cambiarTipo(string $tipo): void
    {
        $this->empresa->update(['tipo' => $tipo]);
        $this->usuario->unsetRelation('empresa');
    }

    /** Crea un producto con su stock en el depósito D01. */
    protected function producto(string $codigo, array $attrs = [], float $stock = 10): void
    {
        $d = DB::connection('delphi');
        $d->table('items')->insert(array_merge(['item' => $codigo, 'descr' => 'PRODUCTO ' . $codigo, 'grupnr' => 'MK', 'precio3' => 10000, 'precio1' => 0, 'costo' => 4321.5], $attrs));
        $d->table('itemsdepo')->insert(['depo' => 'D01', 'item' => $codigo, 'qty' => $stock]);
    }

    /**
     * Registra una venta completada de un vendedor con sus renglones: [[item, descr, qty, precio], ...].
     * El total sale de los renglones.
     */
    protected function venta(string $pernr, string $fecha, array $renglones, string $flag = '4'): string
    {
        static $n = 0;
        $invnr = sprintf('%07d', ++$n);
        $d = DB::connection('delphi');
        $d->table('invo1')->insert([
            'invnr' => $invnr, 'pernr' => $pernr, 'fecha' => $fecha, 'flag' => $flag, 'custnr' => '0001',
            'total' => array_sum(array_map(fn ($r) => $r[2] * $r[3], $renglones)),
        ]);
        foreach ($renglones as [$item, $descr, $qty, $precio]) {
            $d->table('invo2')->insert(['invnr' => $invnr, 'item' => $item, 'descr' => $descr, 'qty' => $qty, 'precio' => $precio, 'flag' => '3', 'fecha' => $fecha]);
        }

        return $invnr;
    }

    protected function foto(string $codigo, string $contenido = "\xFF\xD8\xFFfoto"): int
    {
        return (int) DB::connection('delphi')->table('itemsimage')->insertGetId(['item' => $codigo, 'image' => $contenido]);
    }
}
