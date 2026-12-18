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
        return PresupuestoResource::acciones(Action::class);
    }

    public function getFooter(): ?\Illuminate\Contracts\View\View
    {
        if (RegistroPresupuesto::estado($this->record) === 'anulado') {
            return null;
        }
        // Deja el PDF listo para que "Compartir PDF" abra el menú en el mismo toque
        return view('filament.components.precargar-pdf', [
            'url' => route('presupuesto.pdf', $this->record->presnr), 'nombre' => "presupuesto-{$this->record->presnr}.pdf",
        ]);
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
