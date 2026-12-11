<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ClienteResource\Pages;
use App\Filament\Support\CamposDocumento;
use App\Models\Cliente;
use App\Services\Terceros\Documento;
use App\Services\Terceros\RegistroCliente;
use App\Traits\CheckUserAcceso;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Clientes de la base Delphi (tabla `cliente`). Guarda con Services/Terceros/RegistroCliente. */
class ClienteResource extends Resource
{
    use CheckUserAcceso;

    protected static ?string $model            = Cliente::class;
    protected static ?string $navigationIcon   = 'heroicon-o-users';
    protected static ?string $navigationLabel  = 'Clientes';
    protected static ?string $modelLabel       = 'cliente';
    protected static ?string $pluralModelLabel = 'clientes';
    protected static ?string $recordTitleAttribute = 'custname';

    public static function canAccess(): bool
    {
        return self::userHasAcceso('clientes');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return self::canAccess();
    }

    public static function gs($v): string
    {
        return 'Gs. ' . number_format((float) $v, 0, ',', '.');
    }

    public static function form(Form $form): Form
    {
        $s = new RegistroCliente;

        return $form->schema([
            Section::make('Datos del cliente')->schema([
                Grid::make(3)->schema([
                    ...CamposDocumento::make(Documento::TIPOS, 'custname',
                        fn (string $ruc, $nro) => $s->conDocumento($ruc, $nro),
                        fn (object $c) => "{$c->custname} (código {$c->custnr})"),
                    TextInput::make('custname')->label('Nombre o razón social')->required()->maxLength(50)->columnSpan(2)
                        ->extraInputAttributes(['style' => 'text-transform: uppercase']),
                    TextInput::make('shortname')->label('Nombre de fantasía')->maxLength(40)
                        ->helperText('Opcional. Sale en la factura electrónica.'),
                    TextInput::make('contacto')->label('Persona de contacto')->maxLength(30),
                    DatePicker::make('fecha_nacimiento')->label('Fecha de nacimiento')->native(false)->displayFormat('d/m/Y')->maxDate(today()),
                ]),
            ]),

            Section::make('Contacto')->schema([
                Grid::make(3)->schema([
                    TextInput::make('telef1')->label('Teléfono / celular')->tel()->maxLength(20)->placeholder('0981 123 456'),
                    TextInput::make('celular1')->label('Otro teléfono (opcional)')->tel()->maxLength(20),
                    TextInput::make('email')->label('Correo (opcional)')->email()->maxLength(50)
                        ->helperText('La factura electrónica se envía a este correo.'),
                ]),
            ]),

            Section::make('Dirección')->description('Departamento, distrito y ciudad salen en la factura electrónica.')->collapsible()->schema([
                Grid::make(4)->schema([
                    TextInput::make('addr')->label('Dirección')->maxLength(80)->columnSpan(2),
                    TextInput::make('numero_casa')->label('N° de casa')->maxLength(4),
                    TextInput::make('barrio')->label('Barrio')->maxLength(20),
                    Select::make('departamento')->label('Departamento')->options(fn () => $s->departamentos())->searchable()->live()
                        ->afterStateUpdated(function (Set $set) {
                            $set('distrito', null);
                            $set('cod_ciudad', null);
                        }),
                    Select::make('distrito')->label('Distrito')->searchable()->live()
                        ->options(fn (Get $get) => $s->distritos((int) $get('departamento')))
                        ->disabled(fn (Get $get) => !$get('departamento'))
                        ->afterStateUpdated(fn (Set $set) => $set('cod_ciudad', null)),
                    Select::make('cod_ciudad')->label('Ciudad')->searchable()
                        ->options(fn (Get $get) => $s->ciudades((int) $get('distrito')))
                        ->disabled(fn (Get $get) => !$get('distrito')),
                ]),
            ]),

            Section::make('Crédito y precios')->collapsible()->schema([
                Grid::make(4)->schema([
                    Select::make('defprecio')->label('Lista de precios')->options(RegistroCliente::PRECIOS)->default('3')->native(false)
                        ->selectablePlaceholder(false)->helperText('Precio que usa por defecto al venderle.'),
                    TextInput::make('plazo_credito')->label('Plazo de crédito (días)')->numeric()->minValue(0)->maxValue(9999)->default(0),
                    TextInput::make('limite_credito')->label('Límite de crédito (Gs.)')->numeric()->minValue(0)->default(0)
                        ->helperText('0 = sin límite.'),
                    Select::make('pernr')->label('Vendedor asignado')->options(fn () => $s->vendedores())->searchable()->placeholder('Ninguno'),
                    Toggle::make('activo')->label('Activo')->default(true)->inline(false)
                        ->helperText('Un cliente inactivo no aparece para vender.'),
                    Textarea::make('obs')->label('Observación')->rows(2)->maxLength(2000)->columnSpan(3),
                ]),
            ]),

            Section::make('Cuenta')->visibleOn('edit')->schema([
                Grid::make(4)->schema([
                    Placeholder::make('_codigo')->label('Código')->content(fn (?Cliente $record) => $record?->custnr),
                    Placeholder::make('_deuda')->label('Saldo pendiente')->content(fn (?Cliente $record) => self::gs($record?->deuda)),
                    Placeholder::make('_ventas')->label('Ventas')->content(fn (?Cliente $record) => $record
                        ? number_format(DB::connection('delphi')->table('invo1')->where('custnr', $record->custnr)->count(), 0, ',', '.') : '0'),
                    Placeholder::make('_ultmov')->label('Último movimiento')->content(fn (?Cliente $record) => $record?->fecha_ultmov?->format('d/m/Y') ?? '—'),
                ]),
            ]),
        ]);
    }

    /** Búsqueda por nombre (cualquier parte), código, RUC / cédula (con o sin guion) y teléfono. */
    public static function buscar(Builder $q, string $texto): Builder
    {
        $texto = trim($texto);
        $like = '%' . addcslashes($texto, '%_\\') . '%';
        $digitos = preg_replace('/\D/', '', $texto);

        return $q->where(function ($w) use ($texto, $like, $digitos) {
            $w->where('custname', 'like', $like)->orWhere('shortname', 'like', $like)->orWhere('custnr', $texto);
            if (strlen($digitos) >= 3) {
                $d = '%' . $digitos . '%';
                $w->orWhereRaw("REPLACE(COALESCE(ruc, ''), '-', '') LIKE ?", [$d])->orWhere('identidad', 'like', $d)
                    ->orWhereRaw("REPLACE(REPLACE(COALESCE(telef1, ''), ' ', ''), '-', '') LIKE ?", [$d])
                    ->orWhereRaw("REPLACE(REPLACE(COALESCE(celular1, ''), ' ', ''), '-', '') LIKE ?", [$d]);
                if (str_starts_with($digitos, '595') && strlen($digitos) > 6) {     // teléfono internacional → 09…
                    $local = '%' . substr($digitos, 3) . '%';
                    $w->orWhereRaw("REPLACE(REPLACE(COALESCE(telef1, ''), ' ', ''), '-', '') LIKE ?", [$local]);
                }
            }
        });
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('nro', 'desc')
            ->columns([
                TextColumn::make('custnr')->label('Código')->sortable(),
                TextColumn::make('custname')->label('Nombre')->weight('bold')->sortable()->wrap()
                    ->description(fn (Cliente $r) => $r->shortname ?: null)
                    ->searchable(query: fn (Builder $query, string $search) => self::buscar($query, $search)),
                TextColumn::make('ruc')->label('RUC / documento')->placeholder('—')
                    ->state(fn (Cliente $r) => Documento::leer($r->getAttributes())[1] ?: null),
                TextColumn::make('telef1')->label('Teléfono')->placeholder('—')
                    ->state(fn (Cliente $r) => $r->telef1 ?: $r->celular1),
                TextColumn::make('ciudad')->label('Ciudad')->placeholder('—')->toggleable(),
                TextColumn::make('deuda')->label('Saldo')->alignEnd()->sortable()
                    ->formatStateUsing(fn ($state) => (float) $state > 0.009 ? self::gs($state) : '—')
                    ->color(fn ($state) => (float) $state > 0.009 ? 'warning' : null),
                Tables\Columns\IconColumn::make('activo')->label('Activo')->boolean()->alignCenter()
                    ->state(fn (Cliente $r) => $r->activo === null ? true : (bool) $r->activo),
            ])
            ->filters([
                TernaryFilter::make('activo')->label('Estado')->placeholder('Todos')->trueLabel('Activos')->falseLabel('Inactivos')->default(true)
                    ->queries(
                        true: fn (Builder $q) => $q->where(fn ($w) => $w->whereNull('activo')->orWhere('activo', '<>', 0)),
                        false: fn (Builder $q) => $q->where('activo', 0),
                    ),
                SelectFilter::make('tipo')->label('Documento')->options(['ruc' => 'Con RUC (contribuyente)', 'otro' => 'Con cédula u otro', 'sin' => 'Sin documento'])
                    ->query(fn (Builder $q, array $data) => match ($data['value'] ?? null) {
                        'ruc'   => $q->where('ruc', 'like', '%-_'),
                        'otro'  => $q->where(fn ($o) => $o->where(fn ($w) => $w->where('ruc', 'not like', '%-_')->where('ruc', '<>', ''))
                            ->orWhere(fn ($w) => $w->where(fn ($x) => $x->whereNull('ruc')->orWhere('ruc', ''))->where('identidad', '<>', ''))),
                        'sin'   => $q->where(fn ($w) => $w->whereNull('ruc')->orWhere('ruc', ''))->where(fn ($w) => $w->whereNull('identidad')->orWhere('identidad', '')),
                        default => $q,
                    }),
                Tables\Filters\Filter::make('con_saldo')->label('Con saldo pendiente')->toggle()
                    ->query(fn (Builder $q) => $q->where('deuda', '>', 0)),
            ])
            ->actions([
                Tables\Actions\EditAction::make()->label('Editar'),
                Tables\Actions\ActionGroup::make([
                    Tables\Actions\Action::make('activar')
                        ->label(fn (Cliente $r) => $r->activo === null || $r->activo ? 'Desactivar' : 'Activar')
                        ->icon(fn (Cliente $r) => $r->activo === null || $r->activo ? 'heroicon-o-no-symbol' : 'heroicon-o-check-circle')
                        ->requiresConfirmation()
                        ->action(function (Cliente $r) {
                            $nuevo = $r->activo === null || $r->activo ? 0 : 1;
                            DB::connection('delphi')->table('cliente')->where('nro', $r->nro)->update(['activo' => $nuevo]);
                            Notification::make()->title($nuevo ? 'Cliente activado' : 'Cliente desactivado')->success()->send();
                        }),
                    self::accionEliminar(Tables\Actions\DeleteAction::class),
                ]),
            ])
            ->emptyStateHeading('No hay clientes con esos filtros');
    }

    /** Borrar solo si no tiene ventas, cobros ni saldo; si no, se ofrece desactivarlo. */
    public static function accionEliminar(string $clase)
    {
        return $clase::make()
            ->modalDescription('Se borra el cliente. Si ya tiene ventas no se puede borrar: desactivalo.')
            ->before(function ($action, Cliente $record) {
                if ($motivo = (new RegistroCliente)->motivoParaNoEliminar($record)) {
                    Notification::make()->title('No se puede borrar')->body($motivo . ' Podés desactivarlo para que no aparezca al vender.')->warning()->send();
                    $action->cancel();
                }
            });
    }

    public static function getPages(): array
    {
        return [
            'index'  => Pages\ListClientes::route('/'),
            'create' => Pages\CreateCliente::route('/create'),
            'edit'   => Pages\EditCliente::route('/{record}/edit'),
        ];
    }
}
