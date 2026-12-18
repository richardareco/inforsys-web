<?php

namespace App\Filament\Pages;

use App\Filament\Resources\CompraResource;
use App\Filament\Resources\ProveedorResource;
use App\Services\Terceros\DatoInvalido;
use App\Services\Terceros\RegistroProveedor;
use Filament\Support\Exceptions\Halt;
use App\Services\Compras\CompraInvalida;
use App\Services\Compras\RegistroCompra;
use App\Traits\CheckUserAcceso;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

/**
 * Compras → Nueva compra: proveedor, comprobante, fecha, depósito, contado (forma de pago) o crédito (vencimiento) y
 * los productos con cantidad, costo y precios de venta. Al guardar entra el stock al depósito (triggers de compra2).
 */
class NuevaCompraPage extends Page implements HasForms
{
    use CheckUserAcceso, InteractsWithForms;

    protected static ?string $navigationIcon  = 'heroicon-o-truck';
    protected static ?string $navigationLabel = 'Nueva compra';
    protected static ?string $title           = 'Nueva compra';
    protected static ?string $navigationGroup = 'Compras';
    protected static ?int    $navigationSort  = 1;
    protected static ?string $slug            = 'compras/nueva';
    protected static string  $view            = 'filament.pages.nueva-compra-page';

    public ?array $cab = [];

    /** Renglones: item, descr, barra, unit, qty, costo, costo_ant, precio1, precio2, precio3 */
    public array $lineas = [];

    public string $buscar = '';

    public static function canAccess(): bool
    {
        return self::userHasAcceso('compras');
    }

    private function compras(): RegistroCompra
    {
        return new RegistroCompra;
    }

    public function mount(): void
    {
        $depos = $this->compras()->depositos();
        $this->form->fill([
            'fecha'      => today()->toDateString(),
            'depo'       => array_key_first($depos),
            'condicion'  => 'contado',
            'forma_pago' => '1',
            'con_factura' => true,
            'vencimiento' => today()->addDays(30)->toDateString(),
        ]);
    }

    public function form(Form $form): Form
    {
        $c = $this->compras();

        return $form->statePath('cab')->schema([
            Section::make()->schema([
                Grid::make(4)->schema([
                    Select::make('suppnr')->label('Proveedor')->required()->searchable()->columnSpan(2)
                        ->getSearchResultsUsing(fn (string $search) => $c->buscarProveedores($search))
                        ->getOptionLabelUsing(fn ($value) => trim((string) $c->proveedor($value)?->suppname))
                        ->options(fn () => $c->buscarProveedores(''))
                        ->createOptionForm(fn () => ProveedorResource::canAccess() ? ProveedorResource::campos() : null)
                        ->createOptionModalHeading('Nuevo proveedor')
                        ->createOptionUsing(function (array $data) {
                            try {
                                return (new RegistroProveedor)->guardar($data, null, Auth::user())->suppnr;
                            } catch (DatoInvalido $e) {
                                Notification::make()->title('No se pudo registrar el proveedor')->body($e->getMessage())->danger()->send();
                                throw new Halt;
                            }
                        })
                        ->live()
                        ->afterStateUpdated(function ($state, Set $set, Get $get) use ($c) {
                            $plazo = (int) ($c->proveedor($state)?->plazo_credito ?? 0);
                            if ($plazo > 0) {
                                $set('vencimiento', \Carbon\Carbon::parse($get('fecha') ?: today())->addDays($plazo)->toDateString());
                            }
                        }),
                    DatePicker::make('fecha')->label('Fecha de compra')->required()->native(false)->displayFormat('d/m/Y')->maxDate(today())->live(),
                    Select::make('depo')->label('Depósito')->required()->options(fn () => $c->depositos())->native(false)
                        ->helperText('Donde entra la mercadería.'),
                ]),
                Grid::make(4)->schema([
                    Toggle::make('con_factura')->label('Compra con factura')->live()->inline(false)
                        ->helperText('Con factura suma también al stock contable.'),
                    TextInput::make('comprobante')->label('N° de factura')->placeholder('001-001-0000123')->mask('999-999-9999999')
                        ->visible(fn (Get $get) => (bool) $get('con_factura'))->required(fn (Get $get) => (bool) $get('con_factura')),
                    TextInput::make('timbrado')->label('Timbrado')->placeholder('12345678')->mask('99999999')
                        ->visible(fn (Get $get) => (bool) $get('con_factura')),
                ]),
                Grid::make(4)->schema([
                    Radio::make('condicion')->label('Condición')->options(['contado' => 'Contado', 'credito' => 'Crédito'])->inline()->live()->required(),
                    Radio::make('forma_pago')->label('Forma de pago')->options(RegistroCompra::FORMAS_PAGO)->inline()->live()
                        ->visible(fn (Get $get) => $get('condicion') === 'contado')
                        ->helperText('Efectivo sale de la caja central; transferencia, de la cuenta bancaria.'),
                    Select::make('cuenta')->label('Cuenta bancaria')->options(fn () => $c->cuentasBanco())->native(false)
                        ->visible(fn (Get $get) => $get('condicion') === 'contado' && $get('forma_pago') === '2')
                        ->required(fn (Get $get) => $get('condicion') === 'contado' && $get('forma_pago') === '2'),
                    TextInput::make('referencia')->label('N° de transferencia')->maxLength(30)
                        ->visible(fn (Get $get) => $get('condicion') === 'contado' && $get('forma_pago') === '2'),
                    DatePicker::make('vencimiento')->label('Vence el')->native(false)->displayFormat('d/m/Y')
                        ->visible(fn (Get $get) => $get('condicion') === 'credito')->required(fn (Get $get) => $get('condicion') === 'credito')
                        ->helperText('Queda con saldo pendiente por el total.'),
                ]),
                Textarea::make('obs')->label('Observación')->rows(1)->maxLength(500),
            ]),
        ]);
    }

    // ─────────────────────────── Productos ───────────────────────────

    public function getResultadosProperty(): array
    {
        return $this->compras()->buscarProductos($this->buscar, (string) ($this->cab['depo'] ?? ''));
    }

    /** Enter en el buscador: si es un código exacto (lector de barras) o hay un solo resultado, se agrega. */
    public function agregarPrimero(): void
    {
        $r = $this->resultados;
        $exacto = collect($r)->firstWhere('exacto', true);
        if ($exacto || count($r) === 1) {
            $this->agregar(($exacto ?? $r[0])['item']);
        } elseif (!$r && mb_strlen(trim($this->buscar)) >= 2) {
            Notification::make()->title('No encontramos ese producto')->body('Si es nuevo, registralo con “Nuevo producto”.')->warning()->send();
        }
    }

    /** Código leído con la cámara del celular: se busca y se agrega como si se hubiera pasado por el lector. */
    public function agregarCodigo(string $codigo): void
    {
        $this->buscar = mb_substr(trim($codigo), 0, 40);
        $this->agregarPrimero();
    }

    public function agregar(string $item): void
    {
        foreach ($this->lineas as $i => $l) {
            if ($l['item'] === $item) {
                $this->lineas[$i]['qty'] = (float) $l['qty'] + 1;
                $this->buscar = '';
                $this->dispatch('compra-linea', indice: $i);

                return;
            }
        }

        $linea = $this->compras()->lineaDe($item);
        if (!$linea) {
            return;
        }
        $this->lineas[] = $linea;
        $this->buscar = '';
        $this->dispatch('compra-linea', indice: count($this->lineas) - 1);
    }

    public function quitar(int $i): void
    {
        unset($this->lineas[$i]);
        $this->lineas = array_values($this->lineas);
    }

    public function getTotalProperty(): float
    {
        return round(array_sum(array_map(fn ($l) => (float) ($l['qty'] ?: 0) * (float) ($l['costo'] ?: 0), $this->lineas)));
    }

    public function nuevoProductoAction(): Action
    {
        $c = $this->compras();

        return Action::make('nuevoProducto')
            ->label('Nuevo producto')->icon('heroicon-o-plus-circle')->color('gray')
            ->modalHeading('Registrar un producto nuevo')
            ->modalDescription('Se crea con stock 0 y se agrega a la compra: el stock entra al guardar la compra.')
            ->modalSubmitActionLabel('Registrar y agregar')
            ->fillForm(fn () => ['descr' => preg_match('/\d{6,}/', $this->buscar) ? '' : mb_strtoupper(trim($this->buscar)),
                'scode1' => preg_match('/^\d{6,}$/', trim($this->buscar)) ? trim($this->buscar) : '', 'iva' => '10', 'unit' => 'Unidad'])
            ->form([
                TextInput::make('descr')->label('Descripción')->required()->maxLength(85)->columnSpanFull(),
                Grid::make(3)->schema([
                    TextInput::make('scode1')->label('Código de barras')->maxLength(20),
                    TextInput::make('scode')->label('Referencia')->maxLength(20),
                    Select::make('grupnr')->label('Categoría')->options(fn () => $c->categorias())->searchable(),
                    Select::make('unit')->label('Unidad')->options(['Unidad' => 'Unidad', 'kilo' => 'Kilo', 'Metro' => 'Metro', 'Caja' => 'Caja', 'Litro' => 'Litro'])->native(false),
                    Select::make('iva')->label('IVA')->options(['10' => '10 %', '5' => '5 %', '0' => 'Exenta'])->native(false)->required(),
                    TextInput::make('costo')->label('Costo')->numeric()->minValue(0)->required(),
                    TextInput::make('precio1')->label('Precio 1')->numeric()->minValue(0),
                    TextInput::make('precio2')->label('Precio 2')->numeric()->minValue(0),
                    TextInput::make('precio3')->label('Precio 3')->numeric()->minValue(0)->required(),
                ]),
            ])
            ->action(function (array $data, Action $action) use ($c) {
                try {
                    $item = $c->crearProducto($data, Auth::user());
                } catch (CompraInvalida $e) {
                    Notification::make()->title('No se pudo registrar el producto')->body($e->getMessage())->danger()->send();
                    $action->halt();

                    return;
                }
                $this->agregar($item);
                Notification::make()->title('Producto registrado')->body("Código {$item}. Ya está en la compra.")->success()->send();
            });
    }

    // ─────────────────────────── Guardar ───────────────────────────

    public function guardar(): void
    {
        $cab = $this->form->getState();

        try {
            $r = $this->compras()->registrar($cab, $this->lineas, Auth::user());
        } catch (CompraInvalida $e) {
            Notification::make()->title('No se pudo guardar la compra')->body($e->getMessage())->danger()->send();

            return;
        } catch (\Throwable $e) {
            report($e);
            Notification::make()->title('Error al guardar la compra')->body($e->getMessage())->danger()->send();

            return;
        }

        $credito = ($cab['condicion'] ?? '') === 'credito';
        Notification::make()->title("Compra {$r['compnr']} registrada")
            ->body('Total Gs. ' . number_format($r['total'], 0, ',', '.') . '. El stock ya entró al depósito.' . ($credito ? ' Queda con saldo pendiente.' : ''))
            ->success()->send();

        $this->redirect(CompraResource::getUrl('view', ['record' => $r['nro']]));
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('lista')->label('Compras realizadas')->icon('heroicon-o-list-bullet')->color('gray')
                ->url(fn () => CompraResource::getUrl('index'))->visible(fn () => CompraResource::canAccess()),
        ];
    }
}
