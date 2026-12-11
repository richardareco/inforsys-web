<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ProveedorResource\Pages;
use App\Filament\Support\CamposDocumento;
use App\Models\Proveedor;
use App\Services\Terceros\Documento;
use App\Services\Terceros\RegistroProveedor;
use App\Traits\CheckUserAcceso;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Proveedores de la base Delphi (tabla `proveedor`). Guarda con Services/Terceros/RegistroProveedor. */
class ProveedorResource extends Resource
{
    use CheckUserAcceso;

    protected static ?string $model            = Proveedor::class;
    protected static ?string $navigationIcon   = 'heroicon-o-building-storefront';
    protected static ?string $navigationLabel  = 'Proveedores';
    protected static ?string $modelLabel       = 'proveedor';
    protected static ?string $pluralModelLabel = 'proveedores';
    protected static ?string $navigationGroup  = 'Compras';
    protected static ?int    $navigationSort   = 3;
    protected static ?string $slug             = 'proveedores';
    protected static ?string $recordTitleAttribute = 'suppname';

    public static function canAccess(): bool
    {
        return self::userHasAcceso('proveedores');
    }

    /** Los campos del proveedor; también los usa el alta rápida desde Nueva compra. */
    public static function campos(): array
    {
        $s = new RegistroProveedor;

        return [
            Section::make('Datos del proveedor')->schema([
                Grid::make(3)->schema([
                    ...CamposDocumento::make(RegistroProveedor::TIPOS_DOC, 'suppname',
                        fn (string $ruc, $nro) => $s->conDocumento($ruc, $nro),
                        fn (object $p) => "{$p->suppname} (código {$p->suppnr})"),
                    TextInput::make('suppname')->label('Nombre o razón social')->required()->maxLength(50)->columnSpan(2)
                        ->extraInputAttributes(['style' => 'text-transform: uppercase']),
                    TextInput::make('shortname')->label('Nombre de fantasía')->maxLength(20),
                    TextInput::make('contacto')->label('Persona de contacto')->maxLength(30),
                ]),
            ]),
            Section::make('Contacto y dirección')->schema([
                Grid::make(3)->schema([
                    TextInput::make('telef1')->label('Teléfono / celular')->tel()->maxLength(20),
                    TextInput::make('celular1')->label('Otro teléfono (opcional)')->tel()->maxLength(20),
                    TextInput::make('email')->label('Correo (opcional)')->email()->maxLength(50),
                    TextInput::make('addr')->label('Dirección')->maxLength(80)->columnSpan(2),
                    TextInput::make('ciudad')->label('Ciudad')->maxLength(50)->datalist(fn () => $s->ciudades()),
                    TextInput::make('website')->label('Sitio web')->maxLength(50),
                    TextInput::make('pais')->label('País')->maxLength(50)->default('Paraguay'),
                ]),
            ]),
            Section::make('Condiciones')->schema([
                Grid::make(3)->schema([
                    TextInput::make('plazo_credito')->label('Plazo de crédito (días)')->numeric()->minValue(0)->maxValue(9999)->default(0)
                        ->helperText('Propone el vencimiento en las compras a crédito.'),
                    TextInput::make('limite_credito')->label('Límite de crédito (Gs.)')->numeric()->minValue(0)->default(0),
                    Toggle::make('activo')->label('Activo')->default(true)->inline(false)
                        ->helperText('Un proveedor inactivo no aparece al cargar compras.'),
                    Textarea::make('obs')->label('Observación')->rows(2)->maxLength(2000)->columnSpanFull(),
                ]),
            ]),
        ];
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            ...self::campos(),
            Section::make('Cuenta')->visibleOn('edit')->schema([
                Grid::make(3)->schema([
                    Placeholder::make('_codigo')->label('Código')->content(fn (?Proveedor $record) => $record?->suppnr),
                    Placeholder::make('_deuda')->label('Deuda con el proveedor')->content(fn (?Proveedor $record) => CompraResource::gs($record?->deuda)),
                    Placeholder::make('_compras')->label('Compras')->content(fn (?Proveedor $record) => $record
                        ? number_format(DB::connection('delphi')->table('compra1')->where('suppnr', $record->suppnr)
                            ->where(fn ($w) => $w->whereNull('anulado')->orWhere('anulado', 0))->count(), 0, ',', '.') : '0'),
                ]),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('suppname')
            ->columns([
                TextColumn::make('suppnr')->label('Código')->sortable(),
                TextColumn::make('suppname')->label('Nombre')->weight('bold')->sortable()->wrap()
                    ->description(fn (Proveedor $r) => $r->contacto ? 'Contacto: ' . $r->contacto : null)
                    ->searchable(query: function (Builder $query, string $search) {
                        $like = '%' . addcslashes(trim($search), '%_\\') . '%';
                        $dig = preg_replace('/\D/', '', $search);

                        return $query->where(function ($w) use ($like, $search, $dig) {
                            $w->where('suppname', 'like', $like)->orWhere('shortname', 'like', $like)->orWhere('suppnr', trim($search));
                            if (strlen($dig) >= 3) {
                                $w->orWhereRaw("REPLACE(COALESCE(ruc, ''), '-', '') LIKE ?", ["%{$dig}%"])
                                    ->orWhereRaw("REPLACE(REPLACE(COALESCE(telef1, ''), ' ', ''), '-', '') LIKE ?", ["%{$dig}%"]);
                            }
                        });
                    }),
                TextColumn::make('ruc')->label('RUC / documento')->placeholder('—'),
                TextColumn::make('telef1')->label('Teléfono')->placeholder('—')->state(fn (Proveedor $r) => $r->telef1 ?: $r->celular1),
                TextColumn::make('ciudad')->label('Ciudad')->placeholder('—')->toggleable(),
                TextColumn::make('plazo_credito')->label('Plazo')->formatStateUsing(fn ($state) => (int) $state > 0 ? $state . ' días' : 'Contado')->toggleable(),
                TextColumn::make('deuda')->label('Deuda')->alignEnd()->sortable()
                    ->formatStateUsing(fn ($state) => (float) $state > 0.009 ? CompraResource::gs($state) : '—')
                    ->color(fn ($state) => (float) $state > 0.009 ? 'warning' : null),
                Tables\Columns\IconColumn::make('activo')->label('Activo')->boolean()->alignCenter()
                    ->state(fn (Proveedor $r) => $r->activo === null ? true : (bool) $r->activo),
            ])
            ->filters([
                TernaryFilter::make('activo')->label('Estado')->placeholder('Todos')->trueLabel('Activos')->falseLabel('Inactivos')->default(true)
                    ->queries(
                        true: fn (Builder $q) => $q->where(fn ($w) => $w->whereNull('activo')->orWhere('activo', '<>', 0)),
                        false: fn (Builder $q) => $q->where('activo', 0),
                    ),
                Tables\Filters\Filter::make('con_deuda')->label('Con deuda')->toggle()->query(fn (Builder $q) => $q->where('deuda', '>', 0)),
            ])
            ->actions([
                Tables\Actions\EditAction::make()->label('Editar'),
                Tables\Actions\ActionGroup::make([
                    Tables\Actions\Action::make('compras')->label('Ver sus compras')->icon('heroicon-o-clipboard-document-list')
                        ->visible(fn () => CompraResource::canAccess())
                        ->url(fn (Proveedor $r) => CompraResource::getUrl('index', ['tableFilters' => [
                            'suppnr' => ['value' => $r->suppnr], 'estado' => ['value' => 'vigente'], 'periodo' => ['desde' => null, 'hasta' => null]]])),
                    Tables\Actions\Action::make('activar')
                        ->label(fn (Proveedor $r) => $r->activo === null || $r->activo ? 'Desactivar' : 'Activar')
                        ->icon(fn (Proveedor $r) => $r->activo === null || $r->activo ? 'heroicon-o-no-symbol' : 'heroicon-o-check-circle')
                        ->requiresConfirmation()
                        ->action(function (Proveedor $r) {
                            $nuevo = $r->activo === null || $r->activo ? 0 : 1;
                            DB::connection('delphi')->table('proveedor')->where('nro', $r->nro)->update(['activo' => $nuevo]);
                            Notification::make()->title($nuevo ? 'Proveedor activado' : 'Proveedor desactivado')->success()->send();
                        }),
                    self::accionEliminar(Tables\Actions\DeleteAction::class),
                ]),
            ])
            ->emptyStateHeading('No hay proveedores con esos filtros');
    }

    public static function accionEliminar(string $clase)
    {
        return $clase::make()
            ->modalDescription('Se borra el proveedor. Si ya tiene compras no se puede borrar: desactivalo.')
            ->before(function ($action, Proveedor $record) {
                if ($motivo = (new RegistroProveedor)->motivoParaNoEliminar($record)) {
                    Notification::make()->title('No se puede borrar')->body($motivo . ' Podés desactivarlo para que no aparezca al cargar compras.')->warning()->send();
                    $action->cancel();
                }
            });
    }

    public static function getPages(): array
    {
        return [
            'index'  => Pages\ListProveedores::route('/'),
            'create' => Pages\CreateProveedor::route('/create'),
            'edit'   => Pages\EditProveedor::route('/{record}/edit'),
        ];
    }
}
