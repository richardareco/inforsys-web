<?php

namespace App\Filament\Support;

use App\Services\Terceros\ConsultaRuc;
use App\Services\Terceros\Documento;
use App\Support\Ruc;
use Filament\Forms\Components\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;

/**
 * Tipo y número de documento de un cliente o proveedor, con la consulta del RUC a la SET (si la empresa la activó).
 * $buscar(ruc, ?nro) devuelve el registro que ya tiene ese documento (para no duplicarlo).
 */
class CamposDocumento
{
    /**
     * @param array<string,string> $tipos
     * @param callable(string, ?int): ?object $buscar
     * @param callable(object): string $describir  texto «NOMBRE (código X)» del registro encontrado
     */
    public static function make(array $tipos, string $campoNombre, callable $buscar, callable $describir): array
    {
        return [
            Select::make('tipo_doc')->label('Tipo de documento')->options($tipos)->default('ruc')->required()->native(false)->live()
                ->selectablePlaceholder(false),
            TextInput::make('documento')->label(fn (Get $get) => $get('tipo_doc') === 'ruc' ? 'RUC' : 'Número de documento')
                ->placeholder(fn (Get $get) => $get('tipo_doc') === 'ruc' ? '80012345-6' : null)
                ->maxLength(20)
                ->hidden(fn (Get $get) => $get('tipo_doc') === 'sin')
                ->required(fn (Get $get) => $get('tipo_doc') !== 'sin')
                ->helperText(fn (Get $get) => $get('tipo_doc') === 'ruc' ? 'Con o sin guion; se valida el dígito verificador.' : null)
                ->live(onBlur: true)
                ->afterStateUpdated(function (?string $state, Set $set, Get $get) {
                    if ($get('tipo_doc') !== 'ruc' && Ruc::pareceRuc($state)) {
                        $set('tipo_doc', 'ruc');
                    }
                    if (($get('tipo_doc') === 'ruc' || Ruc::pareceRuc($state)) && ($n = Ruc::normalizar($state))) {
                        $set('documento', $n);
                    }
                })
                ->rule(fn (Get $get) => function (string $attribute, $value, \Closure $fail) use ($get) {
                    try {
                        Documento::columnas((string) $get('tipo_doc'), $value, false);
                    } catch (\InvalidArgumentException $e) {
                        $fail($e->getMessage());
                    }
                })
                ->suffixAction(
                    Action::make('consultarRuc')->icon('heroicon-m-magnifying-glass')->tooltip('Consultar en la SET')
                        ->visible(fn (Get $get) => $get('tipo_doc') === 'ruc' && ConsultaRuc::habilitada())
                        ->action(function (Get $get, Set $set, ?Model $record) use ($campoNombre, $buscar, $describir) {
                            $ruc = Ruc::normalizar($get('documento'));
                            if (!$ruc) {
                                Notification::make()->title(Ruc::MENSAJE)->warning()->send();

                                return;
                            }
                            $set('documento', $ruc);
                            if ($otro = $buscar($ruc, $record?->getKey())) {
                                Notification::make()->title('Ya está registrado')->body($describir($otro) . ' tiene ese RUC.')->warning()->send();

                                return;
                            }
                            $r = (new ConsultaRuc)->consultar($ruc);
                            if (!$r['ok']) {
                                Notification::make()->title($r['mensaje'])->warning()->send();

                                return;
                            }
                            $actual = trim((string) $get($campoNombre));
                            if ($actual === '' || $actual === (string) $get('_nombre_set')) {
                                $set($campoNombre, $r['nombre']);
                                $set('_nombre_set', $r['nombre']);
                            }
                            $n = Notification::make()->title($r['nombre'])->body('RUC ' . $r['ruc'] . ($r['activo'] ? ' · activo en la SET' : ' · estado en la SET: ' . $r['estado']));
                            ($r['activo'] ? $n->success() : $n->warning())->send();
                        })
                ),
            Hidden::make('_nombre_set')->dehydrated(false),
        ];
    }
}
