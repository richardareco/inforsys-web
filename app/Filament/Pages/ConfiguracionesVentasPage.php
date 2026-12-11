<?php

namespace App\Filament\Pages;

use Filament\Pages\Page;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Forms\Components\Tabs;
use Filament\Forms\Components\Tabs\Tab;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;

class ConfiguracionesVentasPage extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-cog-6-tooth';
    protected static ?string $navigationLabel = 'Configuraciones';
    protected static ?string $navigationGroup = 'Administración';
    protected static ?int $navigationSort = 15;
    protected static string $view = 'filament.pages.configuraciones-ventas-page';

    public ?array $data = [];

    public function mount(): void
    {
        // Cargar configuración de la empresa del usuario autenticado
        $empresa = Auth::user()->empresa;

        if ($empresa) {
            $this->form->fill([
                'tipo' => array_key_exists($empresa->tipo, \App\Filament\Pages\PosPage::TIPOS) ? $empresa->tipo : 'general',
                'modulo_caja_enabled' => $empresa->modulo_caja_enabled ?? true,
                'permitir_venta_sin_stock' => $empresa->permitir_venta_sin_stock ?? false,
                'venta_por_medida' => (bool) ($empresa->venta_por_medida ?? false),
                'presupuesto_validez' => (int) ($empresa->presupuesto_validez ?? 15),
                'mostrar_productos_sin_stock' => $empresa->mostrar_productos_sin_stock ?? true,
                'decimales_cantidad' => $empresa->decimales_cantidad ?? 0,
                'decimales_precios' => $empresa->decimales_precios ?? 2,
                'consulta_ruc' => (bool) ($empresa->consulta_ruc ?? false),
                ...$this->datosFactura($empresa),
                'nombre_empresa' => $empresa->nombre ?? '',
                'empresa_id' => $empresa->id ?? '',
            ]);
        }
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Tabs::make('Configuraciones')
                    ->tabs([
                        Tab::make('Ventas')
                            ->schema([
                                Section::make('Tipo de punto de venta')
                                    ->description('Elegí cómo se ve la pantalla de Ventas de esta empresa. Los demás ajustes de esta página aplican a todos los tipos.')
                                    ->schema([
                                        Select::make('tipo')
                                            ->label('Tipo de punto de venta')
                                            ->options(\App\Filament\Pages\PosPage::TIPOS)
                                            ->in(array_keys(\App\Filament\Pages\PosPage::TIPOS))
                                            ->native(false)
                                            ->required()
                                            ->helperText('General: buscador y carrito, el POS de siempre. Supermercado: pensado para lector de códigos de barras y venta rápida. Catálogo / Boutique: los productos se ven como en una tienda online, con foto, y un botón "Información" que muestra la ficha completa del producto.'),
                                    ]),

                                Section::make('Módulo de Caja')
                                    ->description('Controla cómo se procesan las ventas y el registro de pagos.')
                                    ->schema([
                                        Toggle::make('modulo_caja_enabled')
                                            ->label('Módulo de Caja')
                                            ->helperText('Cuando está ACTIVO: el POS cobra y registra el pago en caja al instante. Cuando está INACTIVO: el POS solo guarda la venta, que queda pendiente de cobro, y el cajero la cobra desde el módulo Caja → Cobros.')
                                            ->live(),
                                    ]),

                                Section::make('Validación de Stock')
                                    ->description('Controla si se permite vender productos sin stock disponible.')
                                    ->schema([
                                        Toggle::make('permitir_venta_sin_stock')
                                            ->label('Permitir venta sin stock')
                                            ->helperText('Cuando está ACTIVO: Se permite vender aunque no haya stock. Cuando está INACTIVO: Solo se puede vender si hay stock disponible.')
                                            ->live(),
                                    ]),

                                Section::make('Cantidad y precio en cada producto')
                                    ->description('Para rubros como pisos y revestimientos.')
                                    ->schema([
                                        Toggle::make('venta_por_medida')
                                            ->label('Pedir cantidad y precio (venta por metro)')
                                            ->helperText('Al agregar un producto en Ventas se abre una ventana para cargar la cantidad y el precio. Los productos con unidad «Metro» se venden por caja cerrada: se cargan los metros y se redondea a cajas según los metros por caja del producto.'),
                                    ]),

                                Section::make('Presupuestos')
                                    ->schema([
                                        TextInput::make('presupuesto_validez')
                                            ->label('Validez del presupuesto (días)')
                                            ->numeric()->integer()->minValue(1)->maxValue(365)->required()
                                            ->helperText('Sale en el PDF y en el mensaje de WhatsApp: «Válido hasta el …».'),
                                    ]),

                                Section::make('Visibilidad de Productos')
                                    ->description('Controla qué productos se muestran en el filtro del POS.')
                                    ->schema([
                                        Toggle::make('mostrar_productos_sin_stock')
                                            ->label('Mostrar productos sin stock')
                                            ->helperText('Cuando está ACTIVO: Muestra todos los productos incluso los sin stock. Cuando está INACTIVO: Solo muestra productos con stock disponible.')
                                            ->live(),
                                    ]),
                            ]),

                        Tab::make('Productos')
                            ->schema([
                                Section::make('Formato de Números')
                                    ->description('Configurar cuántos decimales mostrar en cantidad y precios.')
                                    ->schema([
                                        Select::make('decimales_cantidad')
                                            ->label('Decimales en Cantidad/Stock')
                                            ->options([
                                                '0' => '0 decimales (ej: 100)',
                                                '1' => '1 decimal (ej: 100.5)',
                                                '2' => '2 decimales (ej: 100.50)',
                                            ])
                                            ->native(false)
                                            ->required()
                                            ->helperText('Define cuántos decimales mostrar en la cantidad de productos en stock.'),

                                        Select::make('decimales_precios')
                                            ->label('Decimales en Precios')
                                            ->options([
                                                '0' => '0 decimales (ej: 1000)',
                                                '1' => '1 decimal (ej: 1000.5)',
                                                '2' => '2 decimales (ej: 1000.50)',
                                                '3' => '3 decimales (ej: 1000.500)',
                                                '4' => '4 decimales (ej: 1000.5000)',
                                            ])
                                            ->native(false)
                                            ->required()
                                            ->helperText('Define cuántos decimales mostrar en los precios de los productos.'),
                                    ]),
                            ]),

                        Tab::make('Clientes')
                            ->schema([
                                Section::make('Consulta del RUC')
                                    ->schema([
                                        Toggle::make('consulta_ruc')
                                            ->label('Completar el nombre al escribir el RUC')
                                            ->helperText('Al cargar un cliente o proveedor aparece el botón «Consultar en la SET», que trae la razón social desde turuc.com.py (servicio público, el mismo que usa el sistema de escritorio). Solo se envía el número de RUC. Apagado: no sale nada a internet.'),
                                    ]),
                            ]),

                        Tab::make('Facturación electrónica')
                            ->schema([
                                Section::make('Conexión con la API de InforSys')
                                    ->description('Los datos salen del panel de facturación (factura.inforsyspdv.com → API key). Con esto el POS puede emitir Factura además de Ticket.')
                                    ->schema([
                                        Toggle::make('fe_habilitada')->label('Emitir facturas electrónicas desde el POS')->live(),
                                        TextInput::make('fe_empresa_api')->label('Empresa en la API')->placeholder('mi-empresa')->maxLength(60)
                                            ->regex('/^[A-Za-z0-9._-]+$/')->helperText('El nombre que va en la dirección: factura.inforsyspdv.com/api/<empresa>')
                                            ->required(fn (\Filament\Forms\Get $get) => (bool) $get('fe_habilitada')),
                                        TextInput::make('fe_api_key')->label('API key')->password()->revealable()->maxLength(200)
                                            ->placeholder(fn () => $this->facturaConfig()?->api_key ? 'Guardada · dejá vacío para no cambiarla' : 'api_key_...')
                                            ->helperText('Se guarda cifrada y nunca se muestra.')
                                            ->required(fn (\Filament\Forms\Get $get) => (bool) $get('fe_habilitada') && !$this->facturaConfig()?->api_key),
                                        TextInput::make('fe_establecimiento')->label('Establecimiento')->required()->regex('/^\d{3}$/')->placeholder('001')->live(onBlur: true),
                                        TextInput::make('fe_punto')->label('Punto de expedición')->required()->regex('/^\d{3}$/')->placeholder('001')->live(onBlur: true),
                                        \Filament\Forms\Components\Placeholder::make('fe_timbrado')->label('Timbrado y próximo número')
                                            ->content(fn (\Filament\Forms\Get $get) => $this->resumenTimbrado((string) $get('fe_establecimiento'), (string) $get('fe_punto'))),
                                        Select::make('fe_formato_kude')->label('Formato del PDF')->options(['80mm' => 'Ticket 80 mm', 'a4' => 'Hoja A4'])->native(false)->required(),
                                        \Filament\Forms\Components\Actions::make([
                                            \Filament\Forms\Components\Actions\Action::make('probarFactura')->label('Probar conexión')->icon('heroicon-o-signal')->color('gray')
                                                ->action(fn (\Filament\Forms\Get $get) => $this->probarFactura($get('fe_empresa_api'), $get('fe_api_key'))),
                                        ]),
                                    ]),
                            ]),

                        Tab::make('Reportes')
                            ->schema([
                                Section::make('Configuración de Reportes')
                                    ->description('Opciones para exportación y generación de reportes.')
                                    ->schema([
                                        TextInput::make('placeholder2')
                                            ->disabled()
                                            ->label('Próximas configuraciones')
                                            ->default('En desarrollo...'),
                                    ]),
                            ]),
                    ]),
            ])
            ->statePath('data')
            ->inlineLabel();
    }

    public function save(): void
    {
        $empresa = Auth::user()->empresa;

        if (!$empresa) {
            Notification::make()
                ->title('Error')
                ->body('No se encontró la empresa asociada.')
                ->danger()
                ->send();
            return;
        }

        $data = $this->form->getState();

        $empresa->update([
            'tipo' => array_key_exists($data['tipo'] ?? '', \App\Filament\Pages\PosPage::TIPOS) ? $data['tipo'] : $empresa->tipo,
            'modulo_caja_enabled' => $data['modulo_caja_enabled'] ?? true,
            'permitir_venta_sin_stock' => $data['permitir_venta_sin_stock'] ?? false,
            'venta_por_medida' => (bool) ($data['venta_por_medida'] ?? false),
            'presupuesto_validez' => max(1, min(365, (int) ($data['presupuesto_validez'] ?? 15))),
            'mostrar_productos_sin_stock' => $data['mostrar_productos_sin_stock'] ?? true,
            'decimales_cantidad' => $data['decimales_cantidad'] ?? 0,
            'decimales_precios' => $data['decimales_precios'] ?? 2,
            'consulta_ruc' => (bool) ($data['consulta_ruc'] ?? false),
        ]);
        $this->guardarFactura($empresa, $data);

        Notification::make()
            ->title('Configuraciones guardadas')
            ->body('Los cambios se han guardado correctamente.')
            ->success()
            ->send();
    }

    // ─────────────── Facturación electrónica ───────────────

    private function facturaConfig(): ?\App\Models\FacturaConfig
    {
        return \App\Models\FacturaConfig::de(Auth::user()?->empresa);
    }

    private function datosFactura($empresa): array
    {
        $c = \App\Models\FacturaConfig::de($empresa);

        return [
            'fe_habilitada'      => (bool) $c?->habilitada,
            'fe_empresa_api'     => $c?->empresa_api,
            'fe_api_key'         => null,
            'fe_establecimiento' => $c?->establecimiento ?? '001',
            'fe_punto'           => $c?->punto ?? '001',
            'fe_formato_kude'    => $c?->formato_kude ?? '80mm',
        ];
    }

    private function guardarFactura($empresa, array $data): void
    {
        $c = \App\Models\FacturaConfig::firstOrNew(['empresa_id' => $empresa->id]);
        $c->fill([
            'habilitada'      => (bool) ($data['fe_habilitada'] ?? false),
            'empresa_api'     => trim((string) ($data['fe_empresa_api'] ?? '')) ?: null,
            'establecimiento' => $data['fe_establecimiento'] ?? '001',
            'punto'           => $data['fe_punto'] ?? '001',
            'formato_kude'    => in_array($data['fe_formato_kude'] ?? '', ['a4', '80mm'], true) ? $data['fe_formato_kude'] : '80mm',
        ]);
        if (trim((string) ($data['fe_api_key'] ?? '')) !== '') {
            $c->api_key = trim($data['fe_api_key']);
        }
        if ($c->exists || $c->habilitada || $c->empresa_api) {
            $c->save();
        }
        $this->data['fe_api_key'] = null;
    }

    private function resumenTimbrado(string $est, string $punto): string
    {
        try {
            $t = \Illuminate\Support\Facades\DB::connection('delphi')->table('timbrado')
                ->where('nro_sucursal', $est)->where('nro_expedicion', $punto)->orderByDesc('nro')->first();
        } catch (\Throwable) {
            return 'No se pudo leer la tabla timbrado.';
        }
        if (!$t) {
            return "No hay timbrado para {$est}-{$punto}: cargalo en el sistema antes de facturar.";
        }

        return "Timbrado {$t->timbrado} · próxima factura {$est}-{$punto}-" . str_pad((string) (int) $t->secuencia_actual, 7, '0', STR_PAD_LEFT);
    }

    public function probarFactura(?string $empresaApi, ?string $clave): void
    {
        $c = $this->facturaConfig() ?? new \App\Models\FacturaConfig;
        $c->empresa_api = trim((string) $empresaApi) ?: $c->empresa_api;
        if (trim((string) $clave) !== '') {
            $c->api_key = trim($clave);
        }
        if (!$c->empresa_api || !$c->api_key) {
            Notification::make()->title('Cargá la empresa y la API key')->warning()->send();
            return;
        }
        try {
            $r = (new \App\Services\Facturacion\ApiFactura($c))->probar();
        } catch (\App\Services\Facturacion\ApiFacturaError $e) {
            Notification::make()->title('No se pudo conectar')->body($e->getMessage())->danger()->send();
            return;
        }
        $amb = ($r['environment'] ?? '') === 'production' ? 'PRODUCCIÓN (facturas con validez fiscal)' : 'PRUEBAS (sin valor fiscal)';
        Notification::make()->title('Conexión correcta')->body('Empresa ' . ($r['tenant'] ?? $c->empresa_api) . ' · ambiente ' . $amb)->success()->send();
    }

    public static function canAccess(): bool
    {
        return \App\Support\Modulos::permite(Auth::user(), 'configuraciones');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return self::canAccess();
    }
}
