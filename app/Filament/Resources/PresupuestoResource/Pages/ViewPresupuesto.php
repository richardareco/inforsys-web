<?php

namespace App\Filament\Resources\PresupuestoResource\Pages;

use App\Filament\Pages\PosPage;
use App\Filament\Resources\PresupuestoResource;
use App\Services\Ventas\RegistroPresupuesto;
use Filament\Actions\Action;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\Section;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Auth;

class ViewPresupuesto extends ViewRecord
{
    protected static string $resource = PresupuestoResource::class;

    public function getTitle(): string
    {
        return 'Presupuesto ' . $this->record->presnr;
    }

    protected function getHeaderActions(): array
    {
        $acciones = PresupuestoResource::acciones(Action::class);

        // Compartir el PDF como archivo (menú de compartir del celular → WhatsApp); corre en el navegador sin ir al
        // servidor, porque el navegador solo permite compartir en el mismo toque
        array_splice($acciones, 3, 0, [
            Action::make('compartir')->label('Compartir PDF')->icon('heroicon-m-share')->color('primary')
                ->visible(fn () => RegistroPresupuesto::estado($this->record) !== 'anulado')
                ->alpineClickHandler("\$dispatch('compartir-presupuesto-pdf')"),
        ]);

        return $acciones;
    }

    public function getFooter(): ?\Illuminate\Contracts\View\View
    {
        if (RegistroPresupuesto::estado($this->record) === 'anulado') {
            return null;
        }
        $p = $this->record;
        $m = (new RegistroPresupuesto)->mensajeWhatsapp($p->presnr, Auth::user()?->empresa);
        $empresa = Auth::user()?->empresa?->nombre;

        return view('filament.presupuestos.compartir-pdf', ['compartir' => [
            'url'      => route('presupuesto.pdf', $p->presnr),
            'nombre'   => "presupuesto-{$p->presnr}.pdf",
            'titulo'   => "Presupuesto {$p->presnr}",
            'texto'    => "Presupuesto N° {$p->presnr}" . ($empresa ? " de {$empresa}" : '') . ' · Total ' . PresupuestoResource::gs($p->total),
            'whatsapp' => 'https://wa.me/' . ($m['telefono'] ?? '') . '?text=' . rawurlencode($m['texto'] ?? ''),
        ]]);
    }

    public function infolist(Infolist $infolist): Infolist
    {
        $gs = fn ($v) => PresupuestoResource::gs($v);

        return $infolist->schema([
            Section::make()->columns(['default' => 2, 'md' => 4])->schema([
                TextEntry::make('estado')->label('Estado')->badge()
                    ->getStateUsing(fn ($record) => RegistroPresupuesto::estado($record))
                    ->formatStateUsing(fn ($state) => ['anulado' => 'Anulado', 'convertido' => 'Vendido', 'activo' => 'Activo'][$state])
                    ->color(fn ($state) => ['anulado' => 'danger', 'convertido' => 'success', 'activo' => 'info'][$state]),
                TextEntry::make('fecha')->label('Fecha')->date('d/m/Y'),
                TextEntry::make('valido')->label('Válido hasta')
                    ->getStateUsing(fn ($record) => RegistroPresupuesto::validoHasta($record, Auth::user()?->empresa)->format('d/m/Y')),
                TextEntry::make('total')->label('Total')->weight('bold')->size('lg')->formatStateUsing(fn ($state) => $gs($state)),
                TextEntry::make('custname')->label('Cliente')->columnSpan(2)
                    ->getStateUsing(fn ($record) => ($record->custname ?? '') . ' (' . $record->custnr . ')'),
                TextEntry::make('vendedor')->label('Vendedor')->placeholder('—'),
                TextEntry::make('dscto')->label('Descuento')
                    ->formatStateUsing(fn ($state, $record) => (float) $state > 0 ? $gs($state) . " ({$record->pdscto}%)" : '—'),
                TextEntry::make('obs')->label('Observación')->placeholder('—')->columnSpanFull(),
            ]),

            Section::make('Productos')->schema([
                RepeatableEntry::make('lineas')->label('')
                    ->getStateUsing(fn ($record) => array_map(fn ($l) => [
                        'descr'    => $l['descr'],
                        'cantidad' => self::cantidad($l),
                        'precio'   => $gs($l['precio']) . (isset($l['cajas']) ? ' /m²' : ''),
                        'subtotal' => $gs($l['qty'] * $l['precio']),
                    ], (new RegistroPresupuesto)->leer($record->presnr)['lineas'] ?? []))
                    ->columns(['default' => 2, 'md' => 4])
                    ->schema([
                        TextEntry::make('descr')->label('Producto')->weight('bold')->columnSpan(['default' => 2, 'md' => 1]),
                        TextEntry::make('cantidad')->label('Cantidad'),
                        TextEntry::make('precio')->label('Precio'),
                        TextEntry::make('subtotal')->label('Subtotal')->weight('bold'),
                    ]),
            ]),
        ]);
    }

    private static function cantidad(array $l): string
    {
        return isset($l['cajas'])
            ? $l['cajas'] . ' caja(s) · ' . PosPage::numero($l['qty']) . ' m²'
            : PosPage::numero((float) ($l['qty'] ?? 0));
    }
}
