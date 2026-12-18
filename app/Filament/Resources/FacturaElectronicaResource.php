<?php

namespace App\Filament\Resources;

use App\Filament\Resources\FacturaElectronicaResource\Pages;
use App\Models\FacturaElectronica;
use App\Services\Facturacion\EmisionFactura;
use App\Services\Facturacion\FacturaInvalida;
use App\Traits\CheckUserAcceso;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/** Ventas → Facturas electrónicas: las enviadas desde el POS, su estado en SIFEN, reimpresión y reintento. */
class FacturaElectronicaResource extends Resource
{
    use CheckUserAcceso;

    protected static ?string $model            = FacturaElectronica::class;
    protected static ?string $navigationIcon   = 'heroicon-o-document-check';
    protected static ?string $navigationLabel  = 'Facturas electrónicas';
    protected static ?string $modelLabel       = 'factura electrónica';
    protected static ?string $pluralModelLabel = 'Facturas electrónicas';
    protected static ?string $navigationGroup  = 'Ventas';
    protected static ?int    $navigationSort   = 4;
    protected static ?string $slug             = 'facturas-electronicas';

    public static function canAccess(): bool
    {
        return self::userHasAcceso('facturacion');
    }

    public static function canCreate(): bool { return false; }
    public static function canEdit($record): bool { return false; }
    public static function canDelete($record): bool { return false; }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('empresa_id', Auth::user()?->empresa_id ?? 0);
    }

    public static function getNavigationBadge(): ?string
    {
        $n = static::getEloquentQuery()->whereIn('estado', ['ERROR', 'SIN_CONFIRMAR', 'REJECTED', 'NOT_QUEUED'])->count();

        return $n ?: null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->poll('30s')
            ->columns([
                TextColumn::make('created_at')->label('Fecha')->dateTime('d/m/Y H:i')->sortable(),
                TextColumn::make('numero')->label('Factura')->weight('bold')->placeholder('Sin número')->searchable(),
                TextColumn::make('invnr')->label('Venta')->searchable(),
                TextColumn::make('cliente')->label('Cliente')->description(fn (FacturaElectronica $r) => $r->ruc)->searchable(['cliente', 'ruc'])->wrap(),
                TextColumn::make('total')->label('Total')->alignEnd()->formatStateUsing(fn ($state) => 'Gs. ' . number_format((float) $state, 0, ',', '.')),
                TextColumn::make('estado')->label('Estado')->badge()
                    ->formatStateUsing(fn ($state, FacturaElectronica $r) => $r->etiqueta())->color(fn (FacturaElectronica $r) => $r->color()),
                TextColumn::make('respuesta_mensaje')->label('Respuesta')->limit(70)->tooltip(fn (FacturaElectronica $r) => $r->respuesta_mensaje)->wrap()->toggleable(),
                TextColumn::make('cdc')->label('CDC')->copyable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('grupo')->label('Estado')->options([
                    'pendientes' => 'Esperando a SIFEN', 'aprobadas' => 'Aprobadas', 'problemas' => 'Con problemas',
                ])->query(fn (Builder $q, array $data) => match ($data['value'] ?? null) {
                    'pendientes' => $q->whereIn('estado', ['RECEIVED', 'PROCESSING', 'UNKNOWN', 'PENDIENTE']),
                    'aprobadas'  => $q->whereIn('estado', ['APPROVED', 'APPROVED_WITH_OBSERVATION']),
                    'problemas'  => $q->whereIn('estado', ['ERROR', 'SIN_CONFIRMAR', 'REJECTED', 'NOT_QUEUED', 'REVIEW_REQUIRED']),
                    default      => $q,
                }),
            ])
            ->actions([
                Tables\Actions\Action::make('imprimir')->label('PDF')->icon('heroicon-o-printer')
                    ->visible(fn (FacturaElectronica $r) => (bool) $r->cdc)
                    ->url(fn (FacturaElectronica $r) => route('factura.kude', $r), true),
                \App\Support\CompartirPdf::accion(Tables\Actions\Action::class, fn (?FacturaElectronica $record) => $record?->cdc ? [
                    'url'      => route('factura.kude', $record),
                    'nombre'   => "factura-{$record->numero}.pdf",
                    'titulo'   => "Factura {$record->numero}",
                    'texto'    => "Factura electrónica N° {$record->numero}" . ($record->empresa?->nombre ? " de {$record->empresa->nombre}" : '') . ' · Total ' . \App\Support\CompartirPdf::gs($record->total),
                    'telefono' => \App\Support\CompartirPdf::telefonoCliente($record->custnr),
                ] : null),
                Tables\Actions\Action::make('reintentar')->label('Reintentar')->icon('heroicon-o-arrow-path')->color('warning')
                    ->visible(fn (FacturaElectronica $r) => in_array($r->estado, ['ERROR', 'SIN_CONFIRMAR'], true))
                    ->requiresConfirmation()
                    ->modalDescription(fn (FacturaElectronica $r) => $r->estado === 'SIN_CONFIRMAR'
                        ? 'Se reenvía exactamente la misma factura (mismo número). Si ya había llegado, no se duplica.'
                        : 'Se vuelve a armar la factura con los datos actuales del cliente y de la venta, y se envía.')
                    ->action(function (FacturaElectronica $r) {
                        try {
                            $f = EmisionFactura::para(Auth::user()->empresa)->reintentar($r, Auth::user());
                        } catch (FacturaInvalida $e) {
                            Notification::make()->title('No se puede facturar')->body($e->getMessage())->danger()->send();

                            return;
                        }
                        $ok = $f->estado === 'RECEIVED';
                        Notification::make()->title($ok ? "Factura {$f->numero} enviada" : 'Todavía no se pudo enviar')
                            ->body($ok ? null : $f->respuesta_mensaje)->{$ok ? 'success' : 'warning'}()->send();
                    }),
            ])
            ->headerActions([
                Tables\Actions\Action::make('consultar')->label('Consultar estado en SIFEN')->icon('heroicon-o-arrow-path')->color('gray')
                    ->action(function () {
                        $n = EmisionFactura::para(Auth::user()->empresa)?->actualizarEstados(true) ?? 0;
                        Notification::make()->title($n ? "{$n} factura(s) cambiaron de estado" : 'Sin cambios')
                            ->body('SIFEN puede tardar varios minutos en aprobar.')->success()->send();
                    }),
            ])
            ->emptyStateHeading('Todavía no hay facturas electrónicas')
            ->emptyStateDescription('Se emiten desde Ventas eligiendo «Factura» con un cliente con RUC.');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListFacturasElectronicas::route('/')];
    }
}
