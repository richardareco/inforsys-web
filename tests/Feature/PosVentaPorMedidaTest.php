<?php

namespace Tests\Feature;

use App\Filament\Pages\ConfiguracionesVentasPage;
use App\Filament\Pages\PosPage;
use App\Filament\Resources\ItemResource\Pages\EditItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\BaseDelphiSqlite;
use Tests\TestCase;

/**
 * Configuración "Pedir cantidad y precio (venta por metro)": cada producto abre la ventana de cantidad y precio;
 * los productos con unidad Metro se venden por caja cerrada (pack = m² por caja) y la venta se guarda en metros.
 */
class PosVentaPorMedidaTest extends TestCase
{
    use BaseDelphiSqlite, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararDelphi();
        $this->prepararEmpresa(['venta_por_medida' => true, 'modulo_caja_enabled' => false]);
        // 144 m² en cajas de 1,60 m² = 90 cajas
        $this->producto('PISO', ['descr' => 'PORCELANATO 60X60', 'unit' => 'Metro', 'pack' => 1.6, 'precio3' => 85000, 'precio2' => 80000, 'precio1' => 75000, 'costo' => 50000], 144);
        $this->producto('PEG', ['descr' => 'PEGAMENTO 25KG', 'unit' => 'Unidad', 'pack' => 1, 'precio3' => 60000, 'precio2' => 55000, 'precio1' => 50000], 20);
    }

    private function d()
    {
        return DB::connection('delphi');
    }

    public function test_al_agregar_un_piso_abre_la_ventana_en_vez_de_sumar_uno(): void
    {
        Livewire::test(PosPage::class)
            ->call('addToCartKeepSearch', 'PISO')   // la misma llamada que usa la lista de búsqueda
            ->assertSet('cart', [])
            ->assertSet('medida.metro', true)
            ->assertSet('medida.pack', 1.6)
            ->assertSee('Metros cuadrados (m²)')
            ->assertSee('Stock: 144 m² (90 cajas)');
    }

    public function test_vende_por_caja_cerrada_y_guarda_en_metros(): void
    {
        Livewire::test(PosPage::class)
            ->call('abrirMedida', 'PISO')
            ->call('confirmarMedida', 29, 85000)          // 45,5 m² → 28,4 cajas → 29 cajas
            ->assertSet('medida', null)
            ->assertSet('cart.0.cajas', 29)
            ->assertSet('cart.0.qty', 46.4)
            ->assertSee('29 caja(s) · 46,4 m²')
            ->call('openPaymentModal');                    // sin módulo de caja: guarda directo

        $l = $this->d()->table('invo2')->first();
        $this->assertSame([46.4, 85000.0], [(float) $l->qty, (float) $l->precio]);
        $this->assertEqualsWithDelta(144 - 46.4, (float) $this->d()->table('itemsdepo')->where('item', 'PISO')->value('qty'), 0.001);
        $this->assertEqualsWithDelta(3944000, (float) $this->d()->table('invo1')->value('total'), 0.01);
    }

    public function test_no_deja_llevar_mas_cajas_que_el_stock(): void
    {
        Livewire::test(PosPage::class)
            ->call('abrirMedida', 'PISO')
            ->call('confirmarMedida', 91, 85000)
            ->assertNotified('Stock insuficiente')
            ->assertSet('cart', [])
            ->call('confirmarMedida', 90, 85000)
            ->assertSet('cart.0.qty', 144.0);
    }

    public function test_respeta_el_precio_minimo_del_usuario(): void
    {
        $this->usuario->forceFill(['precio_minimo_permitido' => 2])->save();

        Livewire::test(PosPage::class)
            ->call('abrirMedida', 'PISO')
            ->assertSet('medida.precios', ['Precio 3' => 85000.0, 'Precio 2' => 80000.0])
            ->call('confirmarMedida', 2, 79000)
            ->assertNotified('Precio no permitido')
            ->assertSet('cart', [])
            ->call('confirmarMedida', 2, 80000)
            ->assertSet('cart.0.precio', 80000.0);
    }

    public function test_un_producto_por_unidad_tambien_pide_cantidad_y_precio(): void
    {
        Livewire::test(PosPage::class)
            ->call('abrirMedida', 'PEG')
            ->assertSet('medida.metro', false)
            ->assertSee('Cantidad')
            ->call('confirmarMedida', 3, 62000)
            ->assertSet('cart.0.qty', 3)
            ->assertSet('cart.0.precio', 62000.0);
    }

    public function test_tocar_la_linea_la_corrige_sin_duplicarla(): void
    {
        $t = Livewire::test(PosPage::class)
            ->call('abrirMedida', 'PISO')->call('confirmarMedida', 10, 85000)
            ->call('editarMedida', 0)
            ->assertSet('medida.cantidad', 10)
            ->assertSet('medida.index', 0)
            ->call('confirmarMedida', 12, 85000);

        $this->assertCount(1, $t->get('cart'));
        $t->assertSet('cart.0.cajas', 12)->assertSet('cart.0.qty', 19.2);

        // Las acciones viejas de cantidad no rompen una línea por metro: abren la ventana
        $t->call('updateQty', 0, 5)->assertSet('cart.0.qty', 19.2)->assertSet('medida.item', 'PISO');
    }

    public function test_sin_metros_por_caja_avisa_y_no_lo_agrega(): void
    {
        $this->d()->table('items')->where('item', 'PISO')->update(['pack' => 0]);

        Livewire::test(PosPage::class)->call('abrirMedida', 'PISO')
            ->assertNotified('Falta cargar los metros por caja')
            ->assertSet('medida', null);
    }

    public function test_el_carrito_recuperado_recalcula_los_metros(): void
    {
        Livewire::test(PosPage::class)
            ->call('restoreCart', [['item' => 'PISO', 'qty' => 99, 'precio' => 85000, 'cajas' => 5]])
            ->assertSet('cart.0.cajas', 5)
            ->assertSet('cart.0.qty', 8.0);
    }

    public function test_sin_la_configuracion_el_pos_sigue_igual(): void
    {
        $this->empresa->update(['venta_por_medida' => false]);
        $this->usuario->unsetRelation('empresa');

        $t = Livewire::test(PosPage::class)->set('search', 'PEGAMENTO');
        $t->call('addToCartKeepSearch', 'PEG')
            ->assertSet('medida', null)
            ->assertSet('cart.0.qty', 1);
    }

    public function test_configuracion_y_ficha_del_producto(): void
    {
        Livewire::test(ConfiguracionesVentasPage::class)
            ->assertSet('data.venta_por_medida', true)
            ->set('data.venta_por_medida', false)->call('save');
        $this->assertFalse((bool) $this->empresa->fresh()->venta_por_medida);

        Livewire::test(EditItem::class, ['record' => 'PISO'])
            ->assertSet('data.unit', 'Metro')
            ->fillForm(['pack' => 0])->call('save')->assertHasFormErrors(['pack'])
            ->fillForm(['pack' => 1.44])->call('save')->assertHasNoFormErrors();
        $this->assertEqualsWithDelta(1.44, (float) $this->d()->table('items')->where('item', 'PISO')->value('pack'), 0.0001);
    }

    public function test_reconoce_la_unidad_metro(): void
    {
        foreach (['Metro', 'METRO', ' metro ', 'M', 'm2'] as $u) {
            $this->assertTrue(PosPage::esMetro($u), $u);
        }
        foreach (['Unidad', 'kilo', 'Caja', '', null] as $u) {
            $this->assertFalse(PosPage::esMetro($u), (string) $u);
        }
    }
}
