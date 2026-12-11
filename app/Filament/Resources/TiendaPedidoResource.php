<?php

namespace App\Filament\Resources;

use App\Filament\Resources\TiendaPedidoResource\Pages;
use App\Models\TiendaPedido;
use App\Services\Tienda\PedidosTienda;
use App\Services\Ventas\VentaDelphi;
use App\Services\WhatsApp\ReglaDeNegocio;
use App\Traits\CheckUserAcceso;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\Grid;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\Section;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * Ventas → Pedidos de la tienda: pedidos que los clientes hacen desde el carrito de la tienda online.
 * El vendedor los revisa y genera la venta (con caja: cobrada; sin caja: pendiente de cobro en Caja → Cobros).
 */
class TiendaPedidoResource extends Resource
{
    use CheckUserAcceso;

    protected static ?string $model = TiendaPedido::class;

    protected static ?string $navigationIcon   = 'heroicon-o-shopping-cart';
    protected static ?string $navigationLabel  = 'Pedidos de la tienda';
    protected static ?string $modelLabel       = 'pedido';
    protected static ?string $pluralModelLabel = 'Pedidos de la tienda';
    protected static ?string $navigationGroup  = 'Ventas';
    protected static ?int    $navigationSort   = 8;
    protected static ?string $slug             = 'pedidos-tienda';

    public static function canAccess(): bool
    {
        return self::userHasAcceso('pedidos_tienda');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return self::canAccess();
    }

    public static function canCreate(): bool { return false; }
    public static function canEdit($record): bool { return false; }
    public static function canDelete($record): bool { return false; }

    public static function getNavigationBadge(): ?string
    {
        if (!self::canAccess()) {
            return null;
        }
        $n = static::getEloquentQuery()->where('estado', 'pendiente')->count();

        return $n > 0 ? (string) $n : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    /** Solo los pedidos de la empresa del usuario. */
    public static function getEloquentQuery(): Builder
    {
        $user  = Auth::user();
        $query = parent::getEloquentQuery();

        if ($user?->empresa_id) {
            return $query->where('empresa_id', $user->empresa_id);
        }

        return $user?->isSuperAdmin() ? $query : $query->whereRaw('1 = 0');
    }

    public static function gs($v): string
    {
        return 'Gs. ' . number_format((float) $v, 0, ',', '.');
    }

    private static function colorEstado(string $estado): string
    {
        return match ($estado) {
            'pendiente', 'procesando' => 'warning',
            'vendido' => 'success',
            'anulado' => 'danger',
            default => 'gray',
        };
    }

    private static function conCaja(): bool
    {
        return (bool) (Auth::user()?->empresa?->modulo_caja_enabled ?? true);
    }

    /** Enlace a WhatsApp del cliente con un saludo sobre su pedido. */
    public static function urlWhatsApp(TiendaPedido $p): ?string
    {
        $tel = $p->telefonoDigitos();
        $nombre = trim(explode(' ', (string) $p->nombre_cliente)[0] ?? '');

        return $tel === '' ? null : 'https://wa.me/' . $tel . '?text=' . rawurlencode("Hola {$nombre}, te escribimos por tu pedido {$p->codigo} de la tienda web.");
    }

    public static function generarVenta(TiendaPedido $pedido, ?string $cobrar, $livewire = null): void
    {
        try {
            $pedido = (new PedidosTienda)->generarVenta($pedido, Auth::user(), $cobrar);
        } catch (ReglaDeNegocio $e) {
            Notification::make()->title('No se pudo generar la venta')->body($e->getMessage())->danger()->send();

            return;
        } catch (\Throwable $e) {
            report($e);
            Notification::make()->title('Error al generar la venta')->body($e->getMessage())->danger()->send();

            return;
        }

        $cuerpo = $pedido->cobrado
            ? 'Se descontó el stock y se registró el cobro en caja (' . (VentaDelphi::FORMAS_PAGO[$pedido->forma_cobro] ?? $pedido->forma_cobro) . ').'
            : 'Se descontó el stock. La venta quedó pendiente de cobro: la cajera la cobra en Caja → Cobros.';

        Notification::make()->title("Venta {$pedido->venta_invnr} generada ({$pedido->codigo})")->body($cuerpo)->success()
            ->actions([
                \Filament\Notifications\Actions\Action::make('ticket')->label('Imprimir ticket')
                    ->url(route('comprobante.ticket', ['invnr' => $pedido->venta_invnr]), shouldOpenInNewTab: true),
            ])
            ->persistent()->send();
    }

    public static function anular(TiendaPedido $pedido, string $motivo): void
    {
        try {
            (new PedidosTienda)->anular($pedido, Auth::user(), $motivo);
        } catch (ReglaDeNegocio $e) {
            Notification::make()->title('No se pudo anular')->body($e->getMessage())->danger()->send();

            return;
        }

        Notification::make()->title("Pedido {$pedido->codigo} anulado")->body('No se tocó el stock ni las ventas.')->warning()->send();
    }

    private static function textoGenerar(TiendaPedido $p): string
    {
        return self::conCaja()
            ? 'Se generará la venta por ' . self::gs($p->total) . ', se descontará el stock y se registrará el cobro en caja con la forma de pago que elijas.'
            : 'Se generará la venta por ' . self::gs($p->total) . ' y se descontará el stock. La venta queda pendiente de cobro: la cajera la cobra en Caja → Cobros.';
    }

    /** Acción "Generar venta" (la misma en la lista y en el detalle). */
    public static function accionGenerar(string $clase): \Filament\Actions\Action|Tables\Actions\Action
    {
        return $clase::make('generar')
            ->label('Generar venta')->icon('heroicon-o-check-circle')->color('success')
            ->modalHeading(fn (TiendaPedido $record) => "¿Generar la venta del pedido {$record->codigo}?")
            ->modalDescription(fn (TiendaPedido $record) => self::textoGenerar($record))
            ->modalSubmitActionLabel('Sí, generar la venta')
            ->form(fn () => self::conCaja() ? [
                Radio::make('cobrar')->label('Forma de pago del cobro')->options(VentaDelphi::FORMAS_PAGO)->inline()->required(),
            ] : [])
            ->fillForm(fn (TiendaPedido $record) => ['cobrar' => isset(VentaDelphi::FORMAS_PAGO[$record->forma_pago]) ? $record->forma_pago : 'efectivo'])
            ->visible(fn (TiendaPedido $record) => $record->estado === 'pendiente')
            ->action(fn (TiendaPedido $record, array $data) => self::generarVenta($record, $data['cobrar'] ?? null));
    }

    public static function accionAnular(string $clase): \Filament\Actions\Action|Tables\Actions\Action
    {
        return $clase::make('anular')
            ->label('Anular')->icon('heroicon-o-x-circle')->color('danger')
            ->modalHeading(fn (TiendaPedido $record) => "Anular el pedido {$record->codigo}")
            ->form([Textarea::make('motivo')->label('Motivo (lo ve el cliente en el enlace de su pedido)')->required()->maxLength(200)])
            ->visible(fn (TiendaPedido $record) => $record->estado === 'pendiente')
            ->action(fn (TiendaPedido $record, array $data) => self::anular($record, $data['motivo']));
    }

    public static function accionWhatsApp(string $clase): \Filament\Actions\Action|Tables\Actions\Action
    {
        return $clase::make('whatsapp')
            ->label('WhatsApp')->icon('heroicon-o-chat-bubble-left-right')->color('gray')
            ->url(fn (TiendaPedido $record) => self::urlWhatsApp($record), shouldOpenInNewTab: true)
            ->visible(fn (TiendaPedido $record) => self::urlWhatsApp($record) !== null);
    }

    public static function accionTicket(string $clase): \Filament\Actions\Action|Tables\Actions\Action
    {
        return $clase::make('ticket')
            ->label('Ticket')->icon('heroicon-o-printer')->color('gray')
            ->url(fn (TiendaPedido $record) => route('comprobante.ticket', ['invnr' => $record->venta_invnr]), shouldOpenInNewTab: true)
            ->visible(fn (TiendaPedido $record) => $record->estado === 'vendido' && $record->venta_invnr);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('numero')->label('Pedido')->formatStateUsing(fn ($state) => TiendaPedido::codigoDe((int) $state))->weight('bold')
                    ->searchable(query: fn (Builder $query, string $search) => $query->where('numero', (int) preg_replace('/\D+/', '', $search))),
                Tables\Columns\TextColumn::make('created_at')->label('Fecha')->dateTime('d/m/Y H:i')->sortable()->since()->dateTimeTooltip('d/m/Y H:i'),
                Tables\Columns\TextColumn::make('nombre_cliente')->label('Cliente')->searchable()->description(fn (TiendaPedido $r) => $r->telefonoLegible()),
                Tables\Columns\TextColumn::make('entrega_tipo')->label('Entrega')->formatStateUsing(fn ($state) => $state === 'envio' ? 'Envío' : 'Retiro')->badge()->color('gray'),
                Tables\Columns\TextColumn::make('forma_pago')->label('Pago')->formatStateUsing(fn ($state) => VentaDelphi::FORMAS_PAGO[$state] ?? ucfirst((string) $state)),
                Tables\Columns\TextColumn::make('total')->label('Total')->formatStateUsing(fn ($state) => self::gs($state))->alignEnd()->sortable(),
                Tables\Columns\TextColumn::make('estado')->label('Estado')->badge()->color(fn ($state) => self::colorEstado((string) $state))
                    ->formatStateUsing(fn ($state) => TiendaPedido::ESTADOS[$state] ?? $state)
                    ->description(fn (TiendaPedido $r) => $r->venta_invnr ? 'Venta ' . $r->venta_invnr . ($r->cobrado ? ' · cobrada' : ' · a cobrar en caja') : null),
            ])
            ->actions([
                Tables\Actions\ViewAction::make()->label('Ver'),
                self::accionGenerar(Tables\Actions\Action::class),
                self::accionTicket(Tables\Actions\Action::class),
                self::accionAnular(Tables\Actions\Action::class),
            ])
            ->emptyStateIcon('heroicon-o-shopping-cart')
            ->emptyStateHeading('No hay pedidos')
            ->emptyStateDescription('Los pedidos que hagan tus clientes desde la tienda online aparecen acá.')
            ->poll('15s');
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Section::make('Pedido')->schema([
                Grid::make(3)->schema([
                    TextEntry::make('numero')->label('Número')->formatStateUsing(fn ($state) => TiendaPedido::codigoDe((int) $state))->weight('bold'),
                    TextEntry::make('estado')->label('Estado')->badge()->color(fn ($state) => self::colorEstado((string) $state))->formatStateUsing(fn ($state) => TiendaPedido::ESTADOS[$state] ?? $state),
                    TextEntry::make('total')->label('Total')->formatStateUsing(fn ($state) => self::gs($state))->weight('bold'),
                    TextEntry::make('nombre_cliente')->label('Cliente'),
                    TextEntry::make('telefono')->label('Teléfono')->formatStateUsing(fn ($state, TiendaPedido $record) => $record->telefonoLegible())->copyable(),
                    TextEntry::make('created_at')->label('Recibido')->dateTime('d/m/Y H:i'),
                    TextEntry::make('entrega_tipo')->label('Entrega')->formatStateUsing(fn ($state) => $state === 'envio' ? 'Envío a domicilio' : 'Retiro en el local'),
                    TextEntry::make('direccion_entrega')->label('Dirección')->placeholder('—'),
                    TextEntry::make('forma_pago')->label('Pago elegido por el cliente')->formatStateUsing(fn ($state) => VentaDelphi::FORMAS_PAGO[$state] ?? ucfirst((string) $state)),
                    TextEntry::make('ruc')->label('RUC / CI')->placeholder('—'),
                    TextEntry::make('observacion')->label('Aclaración del cliente')->placeholder('—')->columnSpan(2),
                ]),
            ]),
            Section::make('Productos')->description('Precios del sistema al momento del pedido. El stock se descuenta recién al generar la venta.')->schema([
                RepeatableEntry::make('items')->label('')->schema([
                    Grid::make(5)->schema([
                        TextEntry::make('item')->label('Código'),
                        TextEntry::make('descr')->label('Producto')->columnSpan(2),
                        TextEntry::make('cantidad')->label('Cantidad')->formatStateUsing(fn ($state, $record) => rtrim(rtrim(number_format((float) $state, 3, ',', '.'), '0'), ',') . ' x ' . self::gs($record->precio)),
                        TextEntry::make('subtotal')->label('Subtotal')->formatStateUsing(fn ($state) => self::gs($state)),
                    ]),
                ]),
            ]),
            Section::make('Gestión')->schema([
                TextEntry::make('venta_invnr')->label('Venta generada')->placeholder('—'),
                TextEntry::make('cobrado')->label('Cobro')->formatStateUsing(fn ($state, TiendaPedido $record) => $record->estado !== 'vendido' ? '—'
                    : ($state ? 'Cobrada (' . (VentaDelphi::FORMAS_PAGO[$record->forma_cobro] ?? $record->forma_cobro) . ')' : 'Pendiente de cobro en caja')),
                TextEntry::make('gestor.name')->label('Gestionado por')->placeholder('—'),
                TextEntry::make('vendido_at')->label('Venta generada el')->dateTime('d/m/Y H:i')->placeholder('—'),
                TextEntry::make('anulado_at')->label('Anulado el')->dateTime('d/m/Y H:i')->placeholder('—'),
                TextEntry::make('motivo_anulacion')->label('Motivo de anulación')->placeholder('—'),
            ])->columns(3),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTiendaPedidos::route('/'),
            'view'  => Pages\ViewTiendaPedido::route('/{record}'),
        ];
    }
}
