<?php

namespace App\Filament\Resources;

use App\Filament\Pages\NuevaCompraPage;
use App\Filament\Resources\CompraResource\Pages;
use App\Models\Compra;
use App\Services\Compras\CompraInvalida;
use App\Services\Compras\RegistroCompra;
use App\Traits\CheckUserAcceso;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\Grid;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\Section;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** Compras → Compras realizadas: compras a proveedores (compra1/compra2 de Delphi), detalle y anulación. */
class CompraResource extends Resource
{
    use CheckUserAcceso;

    protected static ?string $model            = Compra::class;
    protected static ?string $navigationIcon   = 'heroicon-o-clipboard-document-list';
    protected static ?string $navigationLabel  = 'Compras realizadas';
    protected static ?string $modelLabel       = 'compra';
    protected static ?string $pluralModelLabel = 'Compras realizadas';
    protected static ?string $navigationGroup  = 'Compras';
    protected static ?int    $navigationSort   = 2;
    protected static ?string $slug             = 'compras';

    public static function canAccess(): bool
    {
        return self::userHasAcceso('compras');
    }

    public static function canCreate(): bool { return false; }
    public static function canEdit($record): bool { return false; }
    public static function canDelete($record): bool { return false; }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->select('compra1.*')
            ->selectRaw('(SELECT suppname FROM proveedor WHERE proveedor.suppnr = compra1.suppnr LIMIT 1) AS proveedor_nombre')
            ->selectRaw('(SELECT depo_nombre FROM deposito WHERE deposito.deponr = compra1.depo LIMIT 1) AS deposito_nombre');
    }

    public static function gs($v): string
    {
        return 'Gs. ' . number_format((float) $v, 0, ',', '.');
    }

    public static function condicion(Compra $c): string
    {
        return $c->esCredito() ? 'Crédito' : 'Contado · ' . (RegistroCompra::FORMAS_PAGO[(string) $c->forma_pago] ?? 'Efectivo');
    }

    public static function accionAnular(string $clase): \Filament\Actions\Action|Tables\Actions\Action
    {
        return $clase::make('anular')
            ->label('Anular')->icon('heroicon-o-x-circle')->color('danger')
            ->modalHeading(fn (Compra $record) => "Anular la compra {$record->compnr}")
            ->modalDescription('Se descuenta del depósito el stock que entró con esta compra y se borra el pago de contado (caja central o banco). No se puede deshacer.')
            ->form([Textarea::make('motivo')->label('Motivo')->required()->maxLength(200)])
            ->modalSubmitActionLabel('Sí, anular')
            ->visible(fn (Compra $record) => !$record->anulado)
            ->action(function (Compra $record, array $data) {
                try {
                    (new RegistroCompra)->anular((int) $record->nro, $data['motivo'], Auth::user());
                } catch (CompraInvalida $e) {
                    Notification::make()->title('No se pudo anular')->body($e->getMessage())->danger()->send();

                    return;
                }
                Notification::make()->title("Compra {$record->compnr} anulada")->body('El stock volvió a descontarse del depósito.')->success()->send();
            });
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('nro', 'desc')
            ->columns([
                // En el celular se ven N° compra (con la fecha debajo), proveedor (con factura y condición) y total
                Tables\Columns\TextColumn::make('fecha')->label('Fecha')->date('d/m/Y')->sortable()->visibleFrom('md'),
                Tables\Columns\TextColumn::make('compnr')->label('N° compra')->weight('bold')->searchable()
                    ->description(fn (Compra $record) => $record->fecha ? \Carbon\Carbon::parse($record->fecha)->format('d/m/Y') : null),
                Tables\Columns\TextColumn::make('proveedor_nombre')->label('Proveedor')->placeholder('—')->wrap()
                    ->description(fn (Compra $record) => trim(($record->comprobante ? 'Fact. ' . $record->comprobante . ' · ' : '') . self::condicion($record)
                        . ($record->anulado ? ' · ANULADA' : ((float) $record->saldo > 0 ? ' · saldo ' . self::gs($record->saldo) : ''))))
                    ->searchable(query: fn (Builder $query, string $search) => $query->whereIn('suppnr',
                        DB::connection('delphi')->table('proveedor')->where('suppname', 'like', '%' . addcslashes($search, '%_\\') . '%')->pluck('suppnr'))),
                Tables\Columns\TextColumn::make('comprobante')->label('Factura')->placeholder('Sin factura')->searchable()->visibleFrom('lg'),
                Tables\Columns\TextColumn::make('tipo_compra')->label('Condición')->badge()->visibleFrom('lg')
                    ->color(fn ($state) => (string) $state === '2' ? 'warning' : 'success')
                    ->formatStateUsing(fn ($state, Compra $record) => self::condicion($record)),
                Tables\Columns\TextColumn::make('deposito_nombre')->label('Depósito')->placeholder('—')->toggleable()->visibleFrom('lg'),
                Tables\Columns\TextColumn::make('total')->label('Total')->formatStateUsing(fn ($state) => self::gs($state))->alignEnd()->sortable()
                    ->summarize(Tables\Columns\Summarizers\Sum::make()->label('')->formatStateUsing(fn ($state) => self::gs($state))
                        ->query(fn ($query) => $query->where(fn ($w) => $w->whereNull('anulado')->orWhere('anulado', 0)))),
                Tables\Columns\TextColumn::make('saldo')->label('Saldo')->visibleFrom('lg')->formatStateUsing(fn ($state) => (float) $state > 0 ? self::gs($state) : '—')->alignEnd()
                    ->color(fn ($state) => (float) $state > 0 ? 'warning' : null),
                Tables\Columns\TextColumn::make('anulado')->label('Estado')->badge()->visibleFrom('md')
                    ->formatStateUsing(fn ($state) => $state ? 'Anulada' : 'Vigente')->color(fn ($state) => $state ? 'danger' : 'gray'),
            ])
            ->filters([
                Filter::make('periodo')->form([
                    DatePicker::make('desde')->label('Desde')->native(false)->displayFormat('d/m/Y')->default(today()->startOfMonth()),
                    DatePicker::make('hasta')->label('Hasta')->native(false)->displayFormat('d/m/Y')->default(today()),
                ])->query(fn (Builder $query, array $data) => $query
                    ->when($data['desde'] ?? null, fn ($q, $d) => $q->where('fecha', '>=', $d))
                    ->when($data['hasta'] ?? null, fn ($q, $h) => $q->where('fecha', '<=', $h)))
                    ->indicateUsing(fn (array $data) => ($data['desde'] ?? null) || ($data['hasta'] ?? null)
                        ? 'Período: ' . (($data['desde'] ?? null) ? \Carbon\Carbon::parse($data['desde'])->format('d/m/Y') : '…') . ' al ' . (($data['hasta'] ?? null) ? \Carbon\Carbon::parse($data['hasta'])->format('d/m/Y') : '…')
                        : null),
                SelectFilter::make('suppnr')->label('Proveedor')->searchable()
                    ->options(fn () => (new RegistroCompra)->buscarProveedores('', 500)),
                SelectFilter::make('tipo_compra')->label('Condición')->options(['1' => 'Contado', '2' => 'Crédito']),
                SelectFilter::make('estado')->label('Estado')->options(['vigente' => 'Vigentes', 'anulada' => 'Anuladas', 'saldo' => 'Con saldo pendiente'])
                    ->default('vigente')
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'vigente' => $query->where(fn ($w) => $w->whereNull('anulado')->orWhere('anulado', 0)),
                        'anulada' => $query->where('anulado', 1),
                        'saldo'   => $query->where(fn ($w) => $w->whereNull('anulado')->orWhere('anulado', 0))->where('saldo', '>', 0),
                        default   => $query,
                    }),
            ])
            ->filtersFormColumns(2)
            ->actions([
                Tables\Actions\ActionGroup::make([
                    Tables\Actions\ViewAction::make()->label('Ver'),
                    self::accionAnular(Tables\Actions\Action::class),
                ]),
            ])
            ->emptyStateIcon('heroicon-o-truck')
            ->emptyStateHeading('No hay compras en este período')
            ->emptyStateDescription('Cambiá los filtros o registrá una compra nueva.');
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Section::make('Compra')->schema([
                Grid::make(['default' => 2, 'lg' => 4])->schema([
                    TextEntry::make('compnr')->label('N° compra')->weight('bold'),
                    TextEntry::make('fecha')->label('Fecha')->date('d/m/Y'),
                    TextEntry::make('proveedor_nombre')->label('Proveedor')->placeholder('—'),
                    TextEntry::make('anulado')->label('Estado')->badge()->formatStateUsing(fn ($state) => $state ? 'Anulada' : 'Vigente')->color(fn ($state) => $state ? 'danger' : 'success'),
                    TextEntry::make('comprobante')->label('Factura')->placeholder('Sin factura'),
                    TextEntry::make('timbrado')->label('Timbrado')->placeholder('—'),
                    TextEntry::make('deposito_nombre')->label('Depósito')->formatStateUsing(fn ($state, Compra $record) => trim($record->depo . ' - ' . $state, ' -')),
                    TextEntry::make('tipo_compra')->label('Condición')->formatStateUsing(fn ($state, Compra $record) => self::condicion($record)),
                    TextEntry::make('total')->label('Total')->formatStateUsing(fn ($state) => self::gs($state))->weight('bold'),
                    TextEntry::make('saldo')->label('Saldo pendiente')->formatStateUsing(fn ($state) => self::gs($state)),
                    TextEntry::make('fecha_vncto')->label('Vence')->date('d/m/Y')->visible(fn (Compra $record) => $record->esCredito()),
                    TextEntry::make('usuario')->label('Cargada por')->placeholder('—'),
                    TextEntry::make('obs')->label('Observación')->placeholder('—')->columnSpan(2),
                    TextEntry::make('motivo_anulacion')->label('Motivo de anulación')->visible(fn (Compra $record) => (bool) $record->anulado)->columnSpan(2),
                ]),
            ]),
            Section::make('Productos')->schema([
                RepeatableEntry::make('lineas')->label('')->schema([
                    // Celular: producto arriba (ancho completo) y debajo código, cantidad, costo y subtotal de a dos
                    Grid::make(['default' => 2, 'md' => 6])->schema([
                        TextEntry::make('descr')->label('Producto')->weight('medium')->columnSpan(['default' => 2, 'md' => 2]),
                        TextEntry::make('item')->label('Código'),
                        TextEntry::make('qty')->label('Cantidad')->formatStateUsing(fn ($state) => rtrim(rtrim(number_format((float) $state, 3, ',', '.'), '0'), ',')),
                        TextEntry::make('costo')->label('Costo unit.')->formatStateUsing(fn ($state) => self::gs($state)),
                        TextEntry::make('subtotal')->label('Subtotal')->state(fn ($record) => self::gs((float) $record->qty * (float) $record->costo)),
                    ]),
                ]),
            ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCompras::route('/'),
            'view'  => Pages\ViewCompra::route('/{record}'),
        ];
    }
}
