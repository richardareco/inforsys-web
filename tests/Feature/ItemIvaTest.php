<?php

namespace Tests\Feature;

use App\Filament\Resources\ItemResource\Pages\CreateItem;
use App\Filament\Resources\ItemResource\Pages\EditItem;
use App\Filament\Resources\ItemResource\Pages\ListItems;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\BaseDelphiSqlite;
use Tests\TestCase;

/** IVA del producto (items.iva de Delphi: 10, 5 o 0 = exenta) en el CRUD de Productos. */
class ItemIvaTest extends TestCase
{
    use BaseDelphiSqlite, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararDelphi();
        $this->prepararEmpresa();
        $this->producto('0000010', ['descr' => 'LIBRO', 'iva' => 5]);
        $this->producto('0000011', ['descr' => 'ARROZ', 'iva' => 0]);
    }

    private function iva(string $item): ?int
    {
        $v = DB::connection('delphi')->table('items')->where('item', $item)->value('iva');

        return $v === null ? null : (int) $v;
    }

    public function test_un_producto_nuevo_sale_con_iva_10_por_defecto(): void
    {
        Livewire::test(CreateItem::class)
            ->assertSet('data.iva', 10)
            ->fillForm(['descr' => 'GASEOSA'])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(10, $this->iva('0000012'));
    }

    public function test_se_puede_crear_exenta_o_con_iva_5(): void
    {
        Livewire::test(CreateItem::class)->fillForm(['descr' => 'HUEVOS', 'iva' => 0])->call('create')->assertHasNoFormErrors();
        Livewire::test(CreateItem::class)->fillForm(['descr' => 'REVISTA', 'iva' => 5])->call('create')->assertHasNoFormErrors();

        $this->assertSame([0, 5], [$this->iva('0000012'), $this->iva('0000013')]);
    }

    public function test_al_editar_muestra_y_cambia_el_iva(): void
    {
        Livewire::test(EditItem::class, ['record' => '0000010'])
            ->assertSet('data.iva', 5)
            ->fillForm(['iva' => 10])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(10, $this->iva('0000010'));
    }

    public function test_no_acepta_una_tasa_que_no_existe(): void
    {
        Livewire::test(EditItem::class, ['record' => '0000010'])
            ->fillForm(['iva' => 7])
            ->call('save')
            ->assertHasFormErrors(['iva']);

        $this->assertSame(5, $this->iva('0000010'));
    }

    /** En el panel, Crear y Editar se abren en una ventana sobre el listado. */
    public function test_desde_el_listado_crea_y_edita_el_iva(): void
    {
        Livewire::test(ListItems::class)
            ->mountAction('create')
            ->assertActionDataSet(['iva' => 10])
            ->setActionData(['descr' => 'YERBA', 'iva' => 5])
            ->callMountedAction()
            ->assertHasNoActionErrors();
        $this->assertSame(5, $this->iva('0000012'));   // código generado: último + 1

        Livewire::test(ListItems::class)
            ->callTableAction('edit', '0000011', data: ['iva' => 10])
            ->assertHasNoTableActionErrors();
        $this->assertSame(10, $this->iva('0000011'));
    }

    public function test_el_listado_muestra_y_filtra_por_iva(): void
    {
        Livewire::test(ListItems::class)
            ->assertSee('IVA 5%')
            ->assertSee('Exenta')
            ->filterTable('iva', 0)
            ->assertCanSeeTableRecords(['0000011'])
            ->assertCanNotSeeTableRecords(['0000010']);
    }
}
