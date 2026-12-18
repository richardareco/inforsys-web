<?php

namespace Tests\Feature;

use App\Filament\Pages\PosPage;
use App\Filament\Resources\ItemResource\Pages\ListItems;
use App\Models\Item;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\BaseDelphiSqlite;
use Tests\TestCase;

/** Productos y Ventas buscan igual: cada palabra en cualquier parte (código, referencia, barras, descripción) y en cualquier orden. */
class BusquedaProductosTest extends TestCase
{
    use BaseDelphiSqlite, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararDelphi();
        $this->prepararEmpresa();
        $this->producto('0000576', ['descr' => 'PAPAS FRITAS SABOR CREMA Y CEBOLLA - LA GALHESA', 'scode' => 'PF-CREMA', 'scode1' => '7840001112223']);
        $this->producto('0000577', ['descr' => 'PAPAS FRITAS SABOR ORIGINAL - LA GALHESA']);
        $this->producto('0000900', ['descr' => 'COCA COLA 2L']);
    }

    private function enProductos(string $buscar): array
    {
        return Livewire::test(ListItems::class)->searchTable($buscar)->instance()->getTableRecords()->pluck('item')->sort()->values()->all();
    }

    private function enVentas(string $buscar): array
    {
        $pos = Livewire::test(PosPage::class)->set('search', $buscar);

        return collect($pos->get('searchResults'))->map(fn ($r) => ((array) $r)['item'])->sort()->values()->all();
    }

    public static function busquedas(): array
    {
        return [
            'palabras en orden'       => ['papas galhesa', ['0000576', '0000577']],
            'palabras al revés'       => ['galhesa papas', ['0000576', '0000577']],
            'del final al principio'  => ['cebolla papas', ['0000576']],
            'parte de una palabra'    => ['cebol', ['0000576']],
            'tres palabras mezcladas' => ['crema galhesa fritas', ['0000576']],
            'referencia y palabra'    => ['crema pf-crema', ['0000576']],
            'parte del código'        => ['057', ['0000576', '0000577']],
            'mayúsculas o minúsculas' => ['Coca COLA', ['0000900']],
            'una palabra que falta'   => ['papas coca', []],
            'porcentaje literal'      => ['50%', []],
        ];
    }

    /** @dataProvider busquedas */
    public function test_productos_busca_en_cualquier_orden(string $buscar, array $esperado): void
    {
        $this->assertSame($esperado, $this->enProductos($buscar));
    }

    /** @dataProvider busquedas */
    public function test_ventas_busca_igual_que_productos(string $buscar, array $esperado): void
    {
        $this->assertSame($esperado, $this->enVentas($buscar));
    }

    public function test_productos_encuentra_por_codigo_de_barras(): void
    {
        $this->assertSame(['0000576'], $this->enProductos('7840001112223'));
    }
}
