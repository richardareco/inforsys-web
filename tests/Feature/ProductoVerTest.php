<?php

namespace Tests\Feature;

use App\Filament\Resources\ItemResource\Pages\ListItems;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\Concerns\BaseDelphiSqlite;
use Tests\TestCase;

/** Productos → Ver: además de códigos, precios y stock muestra categoría, proveedor, marca y otros datos del producto. */
class ProductoVerTest extends TestCase
{
    use BaseDelphiSqlite, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararDelphi();
        $this->prepararEmpresa();

        // Columnas de items que tiene Delphi y la base de prueba no trae
        Schema::connection('delphi')->table('items', function (Blueprint $t) {
            $t->string('suppnr', 10)->nullable();
            $t->decimal('stk_minimo', 11, 4)->nullable()->default(0);
            $t->string('ubicacion', 30)->nullable();
            $t->date('fecha_compra')->nullable();
            $t->decimal('ult_compra', 11, 4)->nullable()->default(0);
            $t->date('fecha_venta')->nullable();
        });
        Schema::connection('delphi')->create('proveedor', function (Blueprint $t) {
            $t->increments('nro');
            $t->string('suppnr', 10);
            $t->string('suppname', 100)->nullable();
        });
        $d = DB::connection('delphi');
        $d->table('proveedor')->insert(['suppnr' => '008', 'suppname' => 'DISTRIBUIDORA SUR']);
        $d->table('marca')->insert(['marnr' => '012', 'descr' => 'TOYOTA']);
    }

    private function ver(string $item): string
    {
        return Livewire::test(ListItems::class)->mountTableAction('view', $item)->html();
    }

    public function test_muestra_categoria_proveedor_marca_y_datos_del_producto(): void
    {
        $this->producto('TO-40A', [
            'scode' => 'TO-40A', 'grupnr' => 'MK', 'suppnr' => '008', 'marnr' => '012', 'unit' => 'Unidad', 'iva' => 10,
            'stk_minimo' => 2, 'ubicacion' => 'ESTANTE 3', 'fecha_compra' => '2026-11-20', 'ult_compra' => 12, 'fecha_venta' => '2026-12-15',
        ]);

        $html = $this->ver('TO-40A');

        foreach (['Categoría', 'Maquillaje', 'Proveedor', 'DISTRIBUIDORA SUR', 'Marca', 'TOYOTA', 'Unidad', 'IVA', '10 %',
                  'Stock mínimo', 'Ubicación', 'ESTANTE 3', 'Última compra', '20/11/2026 · 12 unid.', 'Última venta', '15/12/2026'] as $texto) {
            $this->assertStringContainsString($texto, $html, "falta «{$texto}»");
        }
    }

    public function test_solo_muestra_los_datos_que_tiene_cargados(): void
    {
        $this->producto('P1', ['grupnr' => '', 'unit' => 'Unidad', 'iva' => 0]);

        $html = $this->ver('P1');

        $this->assertStringContainsString('Exenta', $html);
        foreach (['Proveedor', 'Marca', 'Stock mínimo', 'Ubicación', 'Última compra', 'Última venta'] as $texto) {
            $this->assertStringNotContainsString(">{$texto}<", $html, "no debería mostrar «{$texto}»");
        }
    }

    public function test_un_codigo_de_categoria_o_proveedor_que_no_existe_se_muestra_igual(): void
    {
        $this->producto('P2', ['grupnr' => '138', 'suppnr' => '999']);

        $html = $this->ver('P2');

        $this->assertStringContainsString('Código 138', $html);
        $this->assertStringContainsString('Código 999', $html);
    }

    public function test_la_ventana_ver_no_tiene_boton_guardar(): void
    {
        $this->producto('P3');

        Livewire::test(ListItems::class)->mountTableAction('view', 'P3')
            ->assertSee('Cerrar')
            ->assertDontSee('>Guardar<', false);
    }
}
