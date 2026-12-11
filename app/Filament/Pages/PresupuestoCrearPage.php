<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\CantidadYPrecio;
use App\Filament\Resources\ClienteResource;
use App\Filament\Resources\PresupuestoResource;
use App\Filament\Support\CamposDocumento;
use App\Models\Cliente;
use App\Services\Terceros\DatoInvalido;
use App\Services\Terceros\Documento;
use App\Services\Terceros\RegistroCliente;
use App\Services\Ventas\PresupuestoInvalido;
use App\Services\Ventas\RegistroPresupuesto;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Url;

/**
 * Nuevo presupuesto / editar un presupuesto activo (?editar=presnr). Pensada para celular y PC: buscador de clientes
 * por nombre, RUC o teléfono, alta rápida de cliente, ventana de cantidad y precio (con venta por metro si la empresa
 * la usa), descuento y observación. Guarda con RegistroPresupuesto (transacción, precio mínimo del usuario).
 */
class PresupuestoCrearPage extends Page
{
    use CantidadYPrecio;

    protected static string  $view  = 'filament.pages.presupuesto-crear';
    protected static ?string $slug  = 'presupuesto/crear';
    protected static bool    $shouldRegisterNavigation = false;

    #[Url]
    public ?string $editar = null;

    public string $search = '';
    public array  $searchResults = [];
    public array  $cart = [];

    public ?string $clienteId = null;
    public string  $clienteNombre = '';
    public string  $clienteDetalle = '';
    public string  $clienteBusqueda = '';
    public array   $clientesEncontrados = [];

    public string $depositoId = 'D01';
    public array  $depositos = [];
    public ?string $vendedorId = null;
    public array  $vendedores = [];
    public bool   $vendedorBloqueado = false;

    public string $obs = '';
    public mixed  $pdscto = 0;

    public static function canAccess(): bool
    {
        return \App\Support\Modulos::permite(auth()->user(), 'presupuestos');
    }

    public function getTitle(): string
    {
        return $this->editar ? "Editar presupuesto {$this->editar}" : 'Nuevo presupuesto';
    }

    public function getBreadcrumbs(): array
    {
        return [PresupuestoResource::getUrl('index') => 'Presupuestos', $this->getTitle()];
    }

    public function mount(): void
    {
        $db = DB::connection('delphi');
        $this->depositos = $db->table('deposito')->orderBy('deponr')->get(['deponr', 'depo_nombre'])
            ->map(fn ($d) => ['id' => (string) $d->deponr, 'nombre' => (string) $d->depo_nombre])->all();
        $this->vendedores = $db->table('personal')->orderBy('pername')->get(['pernr', 'pername'])
            ->map(fn ($p) => ['id' => (string) $p->pernr, 'nombre' => mb_convert_encoding((string) $p->pername, 'UTF-8', 'UTF-8')])->all();

        if ($this->depositos && !collect($this->depositos)->contains('id', $this->depositoId)) {
            $this->depositoId = $this->depositos[0]['id'];
        }
        if ($propio = Auth::user()?->personal_id) {
            $this->vendedorId = (string) $propio;
            $this->vendedorBloqueado = true;
        }

        if ($this->editar) {
            $datos = (new RegistroPresupuesto(Auth::user()))->leer($this->editar);
            if (!$datos || RegistroPresupuesto::estado($datos['cabecera']) !== 'activo') {
                Notification::make()->title('Ese presupuesto no se puede editar')->body('Solo se editan los presupuestos activos.')->warning()->send();
                $this->redirect(PresupuestoResource::getUrl('index'));

                return;
            }
            $p = $datos['cabecera'];
            $this->elegirCliente((string) $p->custnr);
            $this->depositoId = (string) ($p->depo ?: $this->depositoId);
            if (!$this->vendedorBloqueado) {
                $this->vendedorId = $p->pernr ? (string) $p->pernr : null;
            }
            $this->obs = (string) ($p->obs ?? '');
            $this->pdscto = (int) $p->pdscto;
            $this->cart = array_map(fn ($l) => $l + ['stock_depo' => 0], $datos['lineas']);
        }
    }

    // ─────────────── Cliente ───────────────

    public function updatedClienteBusqueda(): void
    {
        $texto = trim($this->clienteBusqueda);
        if (mb_strlen($texto) < 2) {
            $this->clientesEncontrados = [];

            return;
        }
        $this->clientesEncontrados = ClienteResource::buscar(Cliente::query(), $texto)
            ->where(fn ($q) => $q->whereNull('activo')->orWhere('activo', '!=', 0))
            ->orderBy('custname')->limit(15)
            ->get(['custnr', 'custname', 'ruc', 'telef1', 'celular1'])
            ->map(fn ($c) => ['custnr' => (string) $c->custnr, 'nombre' => mb_convert_encoding((string) $c->custname, 'UTF-8', 'UTF-8'),
                'detalle' => self::detalleCliente($c)])->all();
    }

    private static function detalleCliente(object $c): string
    {
        // En las bases viejas hay teléfonos cargados como "-" o "0"
        $tel = collect([$c->celular1, $c->telef1])->map(fn ($t) => trim((string) $t))->first(fn ($t) => preg_match('/\d{6,}/', preg_replace('/\D/', '', $t)));

        return collect([trim((string) $c->ruc) !== '' ? 'RUC ' . trim($c->ruc) : null, $tel])->filter()->implode(' · ');
    }

    public function elegirCliente(string $custnr): void
    {
        $c = DB::connection('delphi')->table('cliente')->where('custnr', $custnr)->first(['custnr', 'custname', 'ruc', 'telef1', 'celular1']);
        if (!$c) {
            return;
        }
        $this->clienteId = (string) $c->custnr;
        $this->clienteNombre = mb_convert_encoding((string) $c->custname, 'UTF-8', 'UTF-8');
        $this->clienteDetalle = self::detalleCliente($c);
        $this->clienteBusqueda = '';
        $this->clientesEncontrados = [];
    }

    public function quitarCliente(): void
    {
        $this->clienteId = null;
        $this->clienteNombre = $this->clienteDetalle = '';
    }

    public function nuevoClienteAction(): Action
    {
        $s = new RegistroCliente;

        return Action::make('nuevoCliente')
            ->label('Nuevo')
            ->icon('heroicon-m-user-plus')
            ->color('gray')
            ->size('sm')
            ->modalHeading('Nuevo cliente')
            ->modalWidth('lg')
            ->modalSubmitActionLabel('Registrar')
            ->fillForm(fn () => ['tipo_doc' => 'ruc', 'custname' => ctype_digit(preg_replace('/[\s.-]/', '', $this->clienteBusqueda)) ? '' : mb_strtoupper(trim($this->clienteBusqueda))])
            ->form([
                ...CamposDocumento::make(Documento::TIPOS, 'custname',
                    fn (string $ruc, $nro) => $s->conDocumento($ruc, $nro),
                    fn (object $c) => "{$c->custname} (código {$c->custnr})"),
                TextInput::make('custname')->label('Nombre o razón social')->required()->maxLength(50)
                    ->extraInputAttributes(['style' => 'text-transform: uppercase']),
                TextInput::make('telef1')->label('Teléfono / celular (opcional)')->tel()->maxLength(20)->placeholder('0981 123 456'),
                TextInput::make('email')->label('Correo (opcional)')->email()->maxLength(50),
            ])
            ->action(function (array $data) use ($s) {
                try {
                    $c = $s->guardar($data + ['activo' => true], null, Auth::user());
                } catch (DatoInvalido $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    throw new Halt;
                }
                $this->elegirCliente((string) $c->custnr);
                Notification::make()->title("Cliente {$c->custname} registrado")->success()->send();
            });
    }

    // ─────────────── Productos ───────────────

    public function updatedSearch(): void
    {
        $term = trim($this->search);
        if (mb_strlen($term) < 2) {
            $this->searchResults = [];

            return;
        }
        $like = '%' . addcslashes($term, '%_\\') . '%';
        $res = DB::connection('delphi')->table('items')
            ->select('item', 'scode', 'scode1', 'descr', 'precio3', 'unit')
            ->selectRaw('COALESCE((SELECT qty FROM itemsdepo WHERE itemsdepo.item = items.item AND itemsdepo.depo = ?), 0) AS stock', [$this->depositoId])
            ->where(fn ($q) => $q->where('descr', 'like', $like)->orWhere('scode', 'like', $like)
                ->orWhere('scode1', $term)->orWhere('item', $term))
            ->orderBy('descr')->limit(20)->get();

        // Código exacto (lector de barras): abre directo la ventana de cantidad y precio
        $exacto = $res->first(fn ($r) => in_array(mb_strtolower($term), array_map('mb_strtolower', array_filter([(string) $r->item, (string) $r->scode, (string) $r->scode1])), true));
        if ($exacto && $res->count() >= 1 && preg_match('/^\S+$/', $term)) {
            $this->searchResults = [];
            $this->abrirMedida((string) $exacto->item);

            return;
        }

        $this->searchResults = $res->map(fn ($r) => ['item' => (string) $r->item, 'descr' => mb_convert_encoding((string) $r->descr, 'UTF-8', 'UTF-8'),
            'codigo' => (string) ($r->scode ?: $r->item), 'precio' => (float) $r->precio3, 'stock' => (float) $r->stock,
            'metro' => $this->medidaPorMetro() && PosPage::esMetro($r->unit)])->all();
    }

    public function agregar(string $item): void
    {
        $this->abrirMedida($item);
    }

    public function quitar(int $index): void
    {
        if (isset($this->cart[$index])) {
            array_splice($this->cart, $index, 1);
        }
    }

    protected function medidaPorMetro(): bool
    {
        return (bool) (Auth::user()?->empresa?->venta_por_medida ?? false);
    }

    protected function medidaControlaStock(): bool
    {
        return false;   // un presupuesto no descuenta stock: se muestra pero no bloquea
    }

    protected function medidaAccion(): string
    {
        return 'Agregar al presupuesto';
    }

    protected function despuesDeMedida(): void
    {
        $this->search = '';
        $this->searchResults = [];
        $this->dispatch('presupuesto-buscar');
    }

    // ─────────────── Totales y guardado ───────────────

    public function subtotal(): float
    {
        return (float) collect($this->cart)->sum(fn ($l) => $l['qty'] * $l['precio']);
    }

    public function descuento(): float
    {
        $p = max(0, min(100, (int) round((float) $this->pdscto)));

        return round($this->subtotal() * $p / 100);
    }

    public function total(): float
    {
        return $this->subtotal() - $this->descuento();
    }

    public function guardar(): void
    {
        try {
            $presnr = (new RegistroPresupuesto(Auth::user()))->guardar([
                'custnr' => $this->clienteId, 'pernr' => $this->vendedorId, 'depo' => $this->depositoId,
                'obs' => $this->obs, 'pdscto' => $this->pdscto,
            ], $this->cart, $this->editar ?: null);
        } catch (PresupuestoInvalido $e) {
            Notification::make()->title('No se pudo guardar')->body($e->getMessage())->warning()->send();

            return;
        }

        Notification::make()->title(($this->editar ? 'Presupuesto actualizado: ' : 'Presupuesto guardado: ') . $presnr)->success()->send();
        $this->redirect(PresupuestoResource::getUrl('view', ['record' => $this->numeroInterno($presnr)]));
    }

    private function numeroInterno(string $presnr): int
    {
        return (int) DB::connection('delphi')->table('presupuesto1')->where('presnr', $presnr)->value('nro');
    }
}
