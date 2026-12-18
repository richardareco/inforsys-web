<?php

namespace App\Filament\Resources;

use App\Filament\Pages\PosPage;
use App\Filament\Pages\PresupuestoCrearPage;
use App\Filament\Resources\PresupuestoResource\Pages;
use App\Models\Presupuesto;
use App\Services\Ventas\PresupuestoInvalido;
use App\Services\Ventas\RegistroPresupuesto;
use Filament\Forms\Components\DatePicker;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Actions\Action;
use Filament\Tables\Actions\ActionGroup;
use Filament\Tables\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** Ventas → Presupuestos (presupuesto1 / presupuesto2 de Delphi). Crear y editar: PresupuestoCrearPage. */
class PresupuestoResource extends Resource
{
    protected static ?string $model            = Presupuesto::class;
    protected static ?string $navigationIcon   = 'heroicon-o-clipboard-document-list';
    protected static ?string $navigationLabel  = 'Presupuestos';
    protected static ?string $modelLabel       = 'presupuesto';
    protected static ?string $pluralModelLabel = 'Presupuestos';
    protected static ?string $navigationGroup  = 'Ventas';
    protected static ?int    $navigationSort   = 3;

    public static function canAccess(): bool
    {
        return \App\Support\Modulos::permite(auth()->user(), 'presupuestos');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return self::canAccess();
    }

    public static function canCreate(): bool { return false; }
    public static function canEdit($record): bool { return false; }
    public static function canDelete($record): bool { return false; }

    public static function getEloquentQuery(): Builder
    {
        $raw = fn (string $sql) => DB::connection('delphi')->raw($sql);

        return parent::getEloquentQuery()
            ->select('nro', 'presnr', 'fecha', 'hora', 'custnr', 'pernr', 'total', 'dscto', 'pdscto', 'obs', 'anulado', 'cerrado', 'enviado', 'depo',
                $raw('(SELECT custname FROM cliente WHERE cliente.custnr = presupuesto1.custnr LIMIT 1) as custname'),
                $raw('(SELECT pername FROM personal WHERE personal.pernr = presupuesto1.pernr LIMIT 1) as vendedor'))
            // Un vendedor solo ve sus presupuestos
            ->when(Auth::user()?->role === 'vendedor' && Auth::user()?->personal_id, fn ($q) => $q->where('pernr', Auth::user()->personal_id));
    }

    public static function gs($v): string
    {
        return 'Gs. ' . number_format((float) $v, 0, ',', '.');
    }

    // ─────────────── Acciones (lista y detalle) ───────────────

    private static function activo($r): bool
    {
        return RegistroPresupuesto::estado($r) === 'activo';
    }

    /** @param class-string $clase Tables\Actions\Action o Filament\Actions\Action */
    public static function acciones(string $clase): array
    {
        return [
            $clase::make('editar')->label('Editar')->icon('heroicon-m-pencil-square')->color('gray')
                ->visible(fn ($record) => self::activo($record))
                ->url(fn ($record) => PresupuestoCrearPage::getUrl(['editar' => $record->presnr])),

            $clase::make('vender')->label('Pasar a ventas')->icon('heroicon-m-shopping-cart')->color('success')
                ->visible(fn ($record) => self::activo($record) && PosPage::canAccess())
                ->url(fn ($record) => PosPage::getUrl(['presupuesto' => $record->presnr])),

            $clase::make('pdf')->label('PDF')->icon('heroicon-m-document-arrow-down')->color('gray')
                ->url(fn ($record) => route('presupuesto.pdf', $record->presnr), true),

            \App\Support\CompartirPdf::accion($clase, fn ($record) => self::compartir($record)),

            $clase::make('whatsapp')->label('WhatsApp')->icon('heroicon-m-chat-bubble-left-ellipsis')->color('success')
                ->visible(fn ($record) => RegistroPresupuesto::estado($record) !== 'anulado')
                ->url(function ($record) {
                    $m = (new RegistroPresupuesto)->mensajeWhatsapp($record->presnr, Auth::user()?->empresa);

                    return $m ? 'https://wa.me/' . ($m['telefono'] ?? '') . '?text=' . rawurlencode($m['texto']) : null;
                }, true),

            $clase::make('anular')->label('Anular')->icon('heroicon-m-x-circle')->color('danger')
                ->visible(fn ($record) => self::activo($record))
                ->requiresConfirmation()
                ->modalHeading(fn ($record) => "¿Anular el presupuesto {$record->presnr}?")
                ->modalDescription('Queda en la lista como anulado y ya no se puede editar ni pasar a ventas.')
                ->modalSubmitActionLabel('Sí, anular')
                ->action(function ($record) {
                    try {
                        (new RegistroPresupuesto(Auth::user()))->anular($record->presnr);
                    } catch (PresupuestoInvalido $e) {
                        Notification::make()->title($e->getMessage())->warning()->send();

                        return;
                    }
                    Notification::make()->title("Presupuesto {$record->presnr} anulado")->success()->send();
                }),
        ];
    }

    /** "Compartir PDF": el PDF del presupuesto; sin compartir archivos, WhatsApp con el detalle en texto. */
    public static function compartir($record): ?array
    {
        if (!$record?->presnr || RegistroPresupuesto::estado($record) === 'anulado') {
            return null;
        }
        $empresa = Auth::user()?->empresa;
        $m = (new RegistroPresupuesto)->mensajeWhatsapp($record->presnr, $empresa);

        return [
            'url'            => route('presupuesto.pdf', $record->presnr),
            'nombre'         => "presupuesto-{$record->presnr}.pdf",
            'titulo'         => "Presupuesto {$record->presnr}",
            'texto'          => "Presupuesto N° {$record->presnr}" . ($empresa?->nombre ? " de {$empresa->nombre}" : '') . ' · Total ' . self::gs($record->total),
            'whatsapp_texto' => $m['texto'] ?? null,
            'telefono'       => $m['telefono'] ?? null,
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('nro', 'desc')
            ->recordUrl(fn ($record) => self::getUrl('view', ['record' => $record]))
            ->columns([
                TextColumn::make('presnr')->label('N°')->searchable()->weight('bold')
                    ->description(fn ($record) => \Illuminate\Support\Carbon::parse($record->fecha)->format('d/m/Y')),
                TextColumn::make('fecha')->label('Fecha')->date('d/m/Y')->sortable()->visibleFrom('lg'),
                TextColumn::make('custname')->label('Cliente')->wrap()
                    ->description(fn ($record) => $record->vendedor ? 'Vendedor: ' . $record->vendedor : null)
                    ->searchable(query: fn (Builder $q, string $s) => $q->whereIn('custnr',
                        ClienteResource::buscar(\App\Models\Cliente::query(), $s)->limit(500)->pluck('custnr'))),
                TextColumn::make('total')->label('Total')->alignEnd()->sortable()->weight('bold')->formatStateUsing(fn ($state) => self::gs($state))
                    ->description(fn ($record) => ['anulado' => 'Anulado', 'convertido' => 'Vendido', 'activo' => 'Activo'][RegistroPresupuesto::estado($record)]),
                TextColumn::make('estado')->label('Estado')->badge()->visibleFrom('md')
                    ->getStateUsing(fn ($record) => RegistroPresupuesto::estado($record))
                    ->formatStateUsing(fn ($state) => ['anulado' => 'Anulado', 'convertido' => 'Vendido', 'activo' => 'Activo'][$state])
                    ->color(fn ($state) => ['anulado' => 'danger', 'convertido' => 'success', 'activo' => 'info'][$state]),
                TextColumn::make('obs')->label('Observación')->limit(40)->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('estado')->label('Estado')
                    ->options(['activo' => 'Activo', 'convertido' => 'Vendido', 'anulado' => 'Anulado'])
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'activo'     => $query->where('anulado', 0)->where('cerrado', 0),
                        'convertido' => $query->where('anulado', 0)->where('cerrado', 1),
                        'anulado'    => $query->where('anulado', 1),
                        default      => $query,
                    }),
                Filter::make('fecha')
                    ->form([
                        DatePicker::make('desde')->label('Desde')->native(false)->displayFormat('d/m/Y'),
                        DatePicker::make('hasta')->label('Hasta')->native(false)->displayFormat('d/m/Y'),
                    ])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['desde'] ?? null, fn ($q, $d) => $q->whereDate('fecha', '>=', $d))
                        ->when($data['hasta'] ?? null, fn ($q, $d) => $q->whereDate('fecha', '<=', $d))),
            ])
            ->actions([
                ActionGroup::make([ViewAction::make()->label('Ver'), ...self::acciones(Action::class)])
                    ->icon('heroicon-m-ellipsis-vertical')->color('gray')->tooltip('Acciones'),
            ])
            ->emptyStateHeading('Todavía no hay presupuestos')
            ->emptyStateDescription('Creá el primero con «Nuevo presupuesto».');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPresupuestos::route('/'),
            'view'  => Pages\ViewPresupuesto::route('/{record}'),
        ];
    }
}
