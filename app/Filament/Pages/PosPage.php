<?php

namespace App\Filament\Pages;

use App\Traits\CheckUserAcceso;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\MaxWidth;
use Illuminate\Support\Facades\DB;

class PosPage extends Page
{
    use CheckUserAcceso;
    protected static string  $view            = 'filament.pages.pos-page';

    /** El catálogo usa todo el ancho de la pantalla (más columnas de productos en monitores grandes); los demás tipos no cambian. */
    public function getMaxContentWidth(): MaxWidth|string|null
    {
        return $this->esCatalogo() ? MaxWidth::Full : parent::getMaxContentWidth();
    }

    /** Tipos de punto de venta que puede tener una empresa (empresas.tipo). */
    public const TIPOS = [
        'general'      => 'General (POS estándar)',
        'supermercado' => 'Supermercado (POS lector de barras)',
        'catalogo'     => 'Catálogo / Boutique (productos con fotos y ficha)',
    ];

    /**
     * Cada empresa usa la vista de su tipo; el resto de la lógica (carrito, cobro, clientes) es la misma.
     * Un tipo desconocido, o una vista que todavía no existe, cae en el POS estándar.
     */
    public function getView(): string
    {
        $vista = match (auth()->user()?->empresa?->tipo ?? 'general') {
            'supermercado' => 'filament.pages.pos-page-minimal',
            'catalogo'     => 'filament.pages.pos-page-catalogo',
            default        => 'filament.pages.pos-page',
        };

        return view()->exists($vista) ? $vista : 'filament.pages.pos-page';
    }

    protected static ?string $navigationIcon  = 'heroicon-o-shopping-cart';
    protected static ?string $navigationLabel = 'Ventas';
    protected static ?string $navigationGroup = 'Ventas';
    protected static ?string $title           = 'Ventas';
    protected static ?int    $navigationSort  = 1;

    // Búsqueda
    public string $search           = '';
    public array  $searchResults    = [];
    public mixed  $categoriaId      = null;

    // Categorías
    public array  $categorias       = [];

    // Catálogo / Boutique: cuántos productos se muestran y si hay más para cargar
    public const CATALOGO_PAGINA = 24;
    public int    $catalogoLimite = self::CATALOGO_PAGINA;
    public bool   $hayMasProductos = false;
    protected bool $sinAutoagregar = false;
    // Modal "Información del producto": ficha (sin costos) y productos relacionados
    public ?string $infoItem = null;
    public array   $infoFicha = [];
    public array   $infoRelacionados = [];

    // Selección de contexto
    public mixed  $clienteId  = null;
    public mixed  $depositoId = null;
    public mixed  $cajeroId   = null;
    public bool   $cajeroLocked = false;

    // Carrito
    public array $cart = [];

    // Modal de pago
    public bool   $showPaymentModal = false;
    public string $paymentMethod    = 'efectivo';
    public float  $amountReceived   = 0;
    public float  $amountQr        = 0;
    public mixed  $lastInvoiceNumber = null;
    public float  $lastTotal         = 0;
    public float  $lastReceived      = 0;
    public string $lastPaymentMethod = 'efectivo';

    // Comprobante: ticket o factura electrónica (si la empresa la configuró). Con cliente con RUC pasa a factura sola;
    // si el usuario lo cambia a mano se respeta hasta que cambie de cliente.
    public string $comprobante = 'ticket';
    public bool   $comprobanteManual = false;
    public ?array $lastFactura = null;
    public string $rucNombreConsultado = '';

    // Ventana de cantidad y precio (configuración "venta por metro"): datos del producto que se está agregando
    public ?array $medida = null;

    // Modal de nuevo cliente
    public bool   $showNewClienteModal = false;
    public mixed  $editingClienteId    = null;
    public string $newClienteName      = '';
    public string $newClienteNacionalidad = '';
    public string $newClienteDireccion = '';
    public string $newClienteTelefono  = '';
    public string $newClienteEmail     = '';
    public string $newClienteRuc       = '';
    public string $newClienteIdentidad = '';

    // Combos para los selects
    public array  $clientes  = [];
    public array  $depositos = [];
    public array  $cajeros   = [];
    public string $clienteName = 'Ocasional';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('fullscreen')
                ->label('Pantalla completa')
                ->icon('heroicon-o-arrows-pointing-out')
                ->color('gray')
                ->outlined()
                ->extraAttributes([
                    'onclick' => "document.body.classList.toggle('pos-fullscreen');
                                  if (document.body.classList.contains('pos-fullscreen')) {
                                      try { document.documentElement.requestFullscreen?.(); } catch(e) {}
                                  } else {
                                      try { document.exitFullscreen?.(); } catch(e) {}
                                  }
                                  return false;"
                ]),
        ];
    }

    public function mount(): void
    {
        $this->showNewClienteModal = false;

        // Ocultar la barra lateral automáticamente en POS
        $this->dispatch('sidebar-collapsed');

        $this->categorias = DB::connection('delphi')
            ->table('grupo')
            ->select('grupnr', 'descr')
            ->orderBy('descr')
            ->get()
            ->map(fn ($g) => (object)[
                'grupnr' => $g->grupnr,
                'descr'  => mb_convert_encoding((string)($g->descr ?? ''), 'UTF-8', 'UTF-8'),
            ])
            ->toArray();

        $this->clientes = DB::connection('delphi')
            ->table('cliente')
            ->select('custnr', 'custname', 'ruc', 'email')
            ->orderByRaw("CASE WHEN custname LIKE '%OCASIONAL%' THEN 0 WHEN custname IS NOT NULL AND custname != '' THEN 1 ELSE 2 END, custname")
            ->get()
            ->map(fn ($c) => (object)[
                'custnr'   => $c->custnr,
                'custname' => mb_convert_encoding((string)($c->custname ?? ''), 'UTF-8', 'UTF-8'),
                'ruc'      => (string)($c->ruc ?? ''),
                'email'    => (string)($c->email ?? ''),
            ])
            ->toArray();

        $this->depositos = DB::connection('delphi')
            ->table('deposito')
            ->select('deponr', 'depo_nombre')
            ->orderBy('deponr')
            ->get()
            ->toArray();

        $this->cajeros = DB::connection('delphi')
            ->table('personal')
            ->select('pernr', 'pername')
            ->orderBy('pernr')
            ->get()
            ->toArray();

        // Cliente por defecto: buscar "OCASIONAL", si no existe usar el primero
        $ocasional = collect($this->clientes)->first(fn ($c) =>
            stripos(trim($c->custname ?? ''), 'OCASIONAL') !== false
        );
        if ($ocasional) {
            $this->clienteId  = $ocasional->custnr;
            $this->clienteName = $ocasional->custname;
        } elseif ($this->clientes) {
            $this->clienteId  = $this->clientes[0]->custnr;
            $this->clienteName = $this->clientes[0]->custname;
        }

        // Depósito por defecto: D01
        $this->depositoId = 'D01';

        // Catálogo / Boutique: la grilla de productos se ve desde el inicio
        if ($this->esCatalogo()) {
            $this->loadCategoryProducts();
        }

        // Vendedor: si el usuario tiene uno asignado, usarlo y bloquearlo
        $userPersonalId = auth()->user()?->personal_id;
        if ($userPersonalId) {
            $userVendedor = collect($this->cajeros)->first(fn ($c) => $c->pernr == $userPersonalId);
            if ($userVendedor) {
                $this->cajeroId = $userVendedor->pernr;
                $this->cajeroLocked = true;
            } elseif ($this->cajeros) {
                $this->cajeroId = $this->cajeros[0]->pernr;
                $this->cajeroLocked = false;
            }
        } elseif ($this->cajeros) {
            $this->cajeroId = $this->cajeros[0]->pernr;
            $this->cajeroLocked = false;
        }
    }

    public function updatedSearch(): void
    {
        $term = trim($this->search);

        // Catálogo: una búsqueda nueva vuelve a la primera tanda de productos
        if (!$this->sinAutoagregar) {
            $this->catalogoLimite = self::CATALOGO_PAGINA;
        }

        if (strlen($term) < 2) {
            if ($this->esCatalogo()) {
                $this->loadCategoryProducts();
            } else {
                $this->searchResults = [];
            }
            return;
        }

        $words = preg_split('/\s+/', $term);
        $mostrarProductosSinStock = auth()->user()?->empresa?->mostrar_productos_sin_stock ?? true;

        $query = DB::connection('delphi')
            ->table('items')
            ->select('items.item', 'items.scode', 'items.scode1', 'items.descr', 'items.precio3 as precio', 'items.costo')
            ->selectRaw(
                'COALESCE((SELECT qty FROM itemsdepo WHERE itemsdepo.item = items.item AND itemsdepo.depo = ?), 0) AS stock_depo',
                [$this->depositoId]
            )
            ->tap(fn ($q) => $this->columnasCatalogo($q))
            ->whereRaw("TRIM(COALESCE(items.item, '')) <> ''")
            ->when(!$mostrarProductosSinStock, fn ($q) => $q->whereRaw(
                'COALESCE((SELECT qty FROM itemsdepo WHERE itemsdepo.item = items.item AND itemsdepo.depo = ?), 0) > 0',
                [$this->depositoId]
            ));

        // Un término numérico largo es un código de barras (lector USB o cámara): se busca en todo el
        // catálogo, sin importar la categoría elegida, y tolerando ceros a la izquierda (UPC-A / EAN-13)
        $esCodigo   = ctype_digit($term) && strlen($term) >= 8;
        $candidatos = [$term];
        if ($esCodigo) {
            $sinCeros   = ltrim($term, '0');
            $candidatos = array_values(array_unique([$term, $sinCeros, '0' . $sinCeros, '00' . $sinCeros]));
        }

        // Filtrar por categoría si está seleccionada (no aplica a códigos de barras)
        if ($this->categoriaId !== null && !$esCodigo) {
            $query->where('items.grupnr', $this->categoriaId);
        }

        if ($esCodigo) {
            $query->where(function ($q) use ($candidatos, $term) {
                $q->whereIn('items.scode1', $candidatos)
                  ->orWhereIn('items.scode', $candidatos)
                  ->orWhereIn('items.item', $candidatos)
                  ->orWhereRaw("CONCAT_WS(' ', items.item, items.scode, items.scode1, items.descr) LIKE ?", ['%' . $term . '%']);
            });
        } else {
            foreach ($words as $word) {
                $query->whereRaw(
                    "CONCAT_WS(' ', items.item, items.scode, items.scode1, items.descr) LIKE ?",
                    ['%' . $word . '%']
                );
            }
        }

        $results = $this->limitarResultados($query
            ->when(!$mostrarProductosSinStock, fn ($q) => $q->where('items.stock', '>', 0))
            ->orderBy('items.descr'));

        // Si el término coincide exactamente con item, scode o scode1 → agregar al carrito automáticamente
        $lowerCandidatos = array_map('strtolower', $candidatos);
        $exact = collect($results)->first(fn ($r) =>
            in_array(strtolower((string) ($r->item   ?? '')), $lowerCandidatos, true) ||
            in_array(strtolower((string) ($r->scode  ?? '')), $lowerCandidatos, true) ||
            in_array(strtolower((string) ($r->scode1 ?? '')), $lowerCandidatos, true)
        );

        if ($exact && !$this->sinAutoagregar) {
            $this->addToCartItem($exact);
            return;
        }

        if ($esCodigo && empty($results)) {
            Notification::make()
                ->title('Código no encontrado')
                ->body("No hay ningún producto con el código {$term}.")
                ->warning()
                ->send();
        }

        $this->searchResults = $results;
    }

    public function updatedCategoriaId(): void
    {
        $this->search = '';
        $this->catalogoLimite = self::CATALOGO_PAGINA;
        $this->loadCategoryProducts();
    }

    public function updatedClienteId(): void
    {
        $cliente = collect($this->clientes)->firstWhere('custnr', $this->clienteId);
        $this->clienteName = $cliente ? $cliente->custname : 'Ocasional';
        $this->comprobanteManual = false;
        $this->comprobanteSegunCliente();
    }

    // ─────────────── Ticket o factura electrónica ───────────────

    private ?\App\Services\Facturacion\EmisionFactura $emision = null;

    public function facturacion(): ?\App\Services\Facturacion\EmisionFactura
    {
        return $this->emision ??= \App\Services\Facturacion\EmisionFactura::para(auth()->user()?->empresa);
    }

    public function facturaHabilitada(): bool
    {
        return (bool) $this->facturacion()?->habilitada();
    }

    /** RUC válido del cliente elegido (o null). */
    public function rucClienteActual(): ?string
    {
        if (!$this->clienteId) {
            return null;
        }

        return \App\Services\Facturacion\EmisionFactura::rucDe(DB::connection('delphi')->table('cliente')->where('custnr', $this->clienteId)->first());
    }

    private function comprobanteSegunCliente(): void
    {
        if ($this->comprobanteManual) {
            return;
        }
        $this->comprobante = $this->facturaHabilitada() && $this->rucClienteActual() ? 'factura' : 'ticket';
    }

    public function elegirComprobante(string $tipo): void
    {
        $this->comprobante = $tipo === 'factura' && $this->facturaHabilitada() ? 'factura' : 'ticket';
        $this->comprobanteManual = true;
        if ($this->comprobante === 'factura' && !$this->rucClienteActual()) {
            Notification::make()->title('Para factura, el cliente necesita un RUC válido')
                ->body('Elegí un cliente con RUC (ej. 80012345-6) o registralo con el botón +.')->warning()->send();
        }
    }

    /** Con factura: lo que impide facturar el carrito actual ([] = se puede). */
    private function problemasFactura(): array
    {
        if ($this->comprobante !== 'factura') {
            return [];
        }

        return $this->facturacion()?->problemas($this->clienteId ? (string) $this->clienteId : null, $this->cart)
            ?? ['La facturación electrónica no está configurada.'];
    }

    /** Lupa del alta de cliente: trae la razón social de la SET (si la empresa activó la consulta). */
    public function consultarRucCliente(): void
    {
        $ruc = \App\Support\Ruc::normalizar($this->newClienteRuc);
        if (!$ruc) {
            Notification::make()->title('RUC inválido')->body(\App\Support\Ruc::MENSAJE)->warning()->send();
            return;
        }
        $this->newClienteRuc = $ruc;

        if (empty($this->editingClienteId) && ($otro = (new \App\Services\Terceros\RegistroCliente)->conDocumento($ruc))) {
            Notification::make()->title('Ese cliente ya está registrado')->body("{$otro->custname} (código {$otro->custnr}) tiene ese RUC. Buscalo en la lista de clientes.")->warning()->send();
            return;
        }
        if (!\App\Services\Terceros\ConsultaRuc::habilitada()) {
            return;
        }

        $r = (new \App\Services\Terceros\ConsultaRuc)->consultar($ruc);
        if (!$r['ok']) {
            Notification::make()->title($r['mensaje'])->warning()->send();
            return;
        }
        $actual = trim($this->newClienteName);
        if ($actual === '' || $actual === $this->rucNombreConsultado) {
            $this->newClienteName = $r['nombre'];
            $this->rucNombreConsultado = $r['nombre'];
        }
        $n = Notification::make()->title($r['nombre'])->body('RUC ' . $r['ruc'] . ($r['activo'] ? ' · activo en la SET' : ' · estado en la SET: ' . $r['estado'] . '. Con un RUC no activo hay que facturar con cédula.'));
        ($r['activo'] ? $n->success() : $n->warning())->send();
    }

    private function loadCategoryProducts(): void
    {
        $mostrarProductosSinStock = auth()->user()?->empresa?->mostrar_productos_sin_stock ?? true;

        $query = DB::connection('delphi')
            ->table('items')
            ->select('items.item', 'items.scode', 'items.scode1', 'items.descr', 'items.precio3 as precio', 'items.costo')
            ->selectRaw(
                'COALESCE((SELECT qty FROM itemsdepo WHERE itemsdepo.item = items.item AND itemsdepo.depo = ?), 0) AS stock_depo',
                [$this->depositoId]
            )
            ->tap(fn ($q) => $this->columnasCatalogo($q))
            // Se ignoran filas sin código (basura en la base): no se pueden vender ni tienen foto
            ->whereRaw("TRIM(COALESCE(items.item, '')) <> ''");

        // Si hay una categoría seleccionada, filtrar por ella
        if ($this->categoriaId !== null) {
            $query->where('items.grupnr', $this->categoriaId);
        }

        // Aplicar filtro de stock si está desactivado
        if (!$mostrarProductosSinStock) {
            $query->whereRaw(
                'COALESCE((SELECT qty FROM itemsdepo WHERE itemsdepo.item = items.item AND itemsdepo.depo = ?), 0) > 0',
                [$this->depositoId]
            );
        }

        $this->searchResults = $this->limitarResultados($query->orderBy('items.descr'));
    }

    public function esCatalogo(): bool
    {
        return (auth()->user()?->empresa?->tipo ?? 'general') === 'catalogo';
    }

    /** Catálogo / Boutique: agrega marca (de la ficha) y si tiene foto, para dibujar la tarjeta sin pedir fotos que no existen. */
    private function columnasCatalogo($query): void
    {
        if (!$this->esCatalogo()) {
            return;
        }

        $query->selectRaw('EXISTS(SELECT 1 FROM itemsimage WHERE itemsimage.item = items.item) AS tiene_foto');
        if (\App\Services\Productos\FichaProducto::tablaExiste()) {
            $query->leftJoin('items_ficha', 'items_ficha.item', '=', 'items.item')->addSelect('items_ficha.marca');
        } else {
            $query->selectRaw('NULL AS marca');
        }
    }

    /**
     * Trae los resultados. En el catálogo se piden uno más que el límite para saber si hay más para "Cargar más";
     * en los demás tipos de POS el límite sigue siendo 12.
     */
    private function limitarResultados($query): array
    {
        if (!$this->esCatalogo()) {
            return $query->limit(12)->get()->toArray();
        }

        $filas = $query->limit($this->catalogoLimite + 1)->get();
        $this->hayMasProductos = $filas->count() > $this->catalogoLimite;

        return $filas->take($this->catalogoLimite)->values()->toArray();
    }

    /** Catálogo: "Cargar más productos" suma otra tanda a la búsqueda o categoría actual (sin agregar nada al carrito). */
    public function cargarMas(): void
    {
        if (!$this->esCatalogo()) {
            return;
        }

        $this->catalogoLimite += self::CATALOGO_PAGINA;
        $this->sinAutoagregar = true;
        if (strlen(trim($this->search)) >= 2) {
            $this->updatedSearch();
        } else {
            $this->loadCategoryProducts();
        }
        $this->sinAutoagregar = false;
    }

    /** Abre la ficha completa del producto para mostrársela a la clienta. Nunca incluye costos. */
    public function verInfoProducto(string $item): void
    {
        if (!$this->esCatalogo() || $item === '' || strlen($item) > 20) {
            return;
        }

        $fichas = app(\App\Services\Productos\FichaProducto::class);
        $ficha  = $fichas->obtener($item, $this->depositoId !== null ? (string) $this->depositoId : null);
        if (!$ficha) {
            Notification::make()->title('Producto no encontrado')->warning()->send();
            return;
        }

        $mostrarSinStock = auth()->user()?->empresa?->mostrar_productos_sin_stock ?? true;
        $relacionados = $fichas->relacionados($item, $ficha['grupnr'], $this->depositoId !== null ? (string) $this->depositoId : null, 4);
        if (!$mostrarSinStock) {
            $relacionados = array_values(array_filter($relacionados, fn ($r) => $r['stock'] > 0));
        }

        $this->infoItem         = $item;
        $this->infoFicha        = $ficha;
        $this->infoRelacionados = $relacionados;
    }

    public function cerrarInfoProducto(): void
    {
        $this->infoItem         = null;
        $this->infoFicha        = [];
        $this->infoRelacionados = [];
    }

    /**
     * "Agregar a la venta" desde la ficha: usa la misma lógica del carrito (stock, sin duplicar líneas) una vez por
     * unidad y se detiene si el stock no alcanza. El producto puede no estar en la grilla (por ejemplo un relacionado).
     */
    public function agregarDesdeFicha(string $item, int $cantidad = 1): void
    {
        if (!$this->esCatalogo() || $item === '' || strlen($item) > 20) {
            return;
        }

        if ($this->ventaPorMedida()) {
            $this->cerrarInfoProducto();
            $this->abrirMedida($item);
            return;
        }

        $cantidad = max(1, min(999, $cantidad));
        $actual   = fn () => (int) (collect($this->cart)->firstWhere('item', $item)['qty'] ?? 0);

        $grilla = $this->searchResults;
        if (!collect($grilla)->contains(fn ($r) => $r->item === $item)) {
            $fila = DB::connection('delphi')->table('items')
                ->select('items.item', 'items.scode', 'items.scode1', 'items.descr', 'items.precio3 as precio', 'items.costo')
                ->selectRaw('COALESCE((SELECT qty FROM itemsdepo WHERE itemsdepo.item = items.item AND itemsdepo.depo = ?), 0) AS stock_depo', [$this->depositoId])
                ->where('items.item', $item)->first();
            if (!$fila) {
                return;
            }
            $this->searchResults[] = $fila;
        }

        $antes = $actual();
        for ($i = 0; $i < $cantidad; $i++) {
            $previa = $actual();
            $this->addToCartKeepSearch($item);
            if ($actual() === $previa) {
                break; // sin stock suficiente: la notificación ya la mostró addToCartKeepSearch
            }
        }

        $this->searchResults = $grilla;

        // Si no alcanzó el stock la ficha queda abierta para que se vea el aviso y se ajuste la cantidad
        if ($actual() >= $antes + $cantidad) {
            $this->cerrarInfoProducto();
        }
    }

    private function addToCartItem(object $item): void
    {
        $idx = collect($this->cart)->search(fn ($c) => $c['item'] === $item->item);

        if ($idx !== false) {
            $this->cart[$idx]['qty']++;
        } else {
            $this->cart[] = [
                'item'       => $item->item,
                'descr'      => $item->descr,
                'qty'        => 1,
                'precio'     => (float) $item->precio,
                'costo'      => (float) $item->costo,
                'stock_depo' => (int)   $item->stock_depo,
            ];
        }

        $this->search        = '';
        $this->searchResults = [];
        $this->dispatch('focus-search');
        if ($this->esCatalogo()) {
            $this->loadCategoryProducts();
        }
    }

    public function updatedDepositoId(): void
    {
        $this->search        = '';
        $this->searchResults = [];
        $this->cart          = [];
        if ($this->esCatalogo()) {
            $this->loadCategoryProducts();
        }
    }

    public function addToCart(string $itemCode): void
    {
        if ($this->ventaPorMedida()) {
            $this->abrirMedida($itemCode);
            return;
        }
        $item = collect($this->searchResults)->first(fn($r) => $r->item === $itemCode);
        if (!$item) return;

        // Validar stock si la configuración lo requiere
        $permitirVentaSinStock = auth()->user()?->empresa?->permitir_venta_sin_stock ?? false;
        if (!$permitirVentaSinStock && $item->stock_depo <= 0) {
            Notification::make()
                ->title('Sin stock disponible')
                ->body("El producto {$item->descr} no tiene stock disponible.")
                ->warning()
                ->send();
            return;
        }

        $idx = collect($this->cart)->search(fn($c) => $c['item'] === $itemCode);

        if ($idx !== false) {
            // Si el producto ya está en el carrito, validar que no se exceda el stock
            $nuevaCantidad = $this->cart[$idx]['qty'] + 1;
            if (!$permitirVentaSinStock && $nuevaCantidad > $item->stock_depo) {
                Notification::make()
                    ->title('Stock insuficiente')
                    ->body("Solo hay {$item->stock_depo} unidades de {$item->descr} disponibles. Ya hay {$this->cart[$idx]['qty']} en el carrito.")
                    ->warning()
                    ->send();
                return;
            }
            $this->cart[$idx]['qty']++;
        } else {
            $this->cart[] = [
                'item'       => $item->item,
                'descr'      => $item->descr,
                'qty'        => 1,
                'precio'     => (float) $item->precio,
                'costo'      => (float) $item->costo,
                'stock_depo' => (int)   $item->stock_depo,
            ];
        }

        // Mobile: limpia búsqueda para el siguiente ítem
        $this->search        = '';
        $this->searchResults = [];
        $this->dispatch('focus-search');
    }

    // Desktop/tablet: agrega al carrito, limpia el input pero mantiene la grilla visible
    public function addToCartKeepSearch(string $itemCode): void
    {
        if ($this->ventaPorMedida()) {
            $this->abrirMedida($itemCode);
            return;
        }
        $item = collect($this->searchResults)->first(fn($r) => $r->item === $itemCode);
        if (!$item) return;

        // Validar stock si la configuración lo requiere
        $permitirVentaSinStock = auth()->user()?->empresa?->permitir_venta_sin_stock ?? false;
        if (!$permitirVentaSinStock && $item->stock_depo <= 0) {
            Notification::make()
                ->title('Sin stock disponible')
                ->body("El producto {$item->descr} no tiene stock disponible.")
                ->warning()
                ->send();
            return;
        }

        $idx = collect($this->cart)->search(fn($c) => $c['item'] === $itemCode);

        if ($idx !== false) {
            // Si el producto ya está en el carrito, validar que no se exceda el stock
            $nuevaCantidad = $this->cart[$idx]['qty'] + 1;
            if (!$permitirVentaSinStock && $nuevaCantidad > $item->stock_depo) {
                Notification::make()
                    ->title('Stock insuficiente')
                    ->body("Solo hay {$item->stock_depo} unidades de {$item->descr} disponibles. Ya hay {$this->cart[$idx]['qty']} en el carrito.")
                    ->warning()
                    ->send();
                return;
            }
            $this->cart[$idx]['qty']++;
        } else {
            $this->cart[] = [
                'item'       => $item->item,
                'descr'      => $item->descr,
                'qty'        => 1,
                'precio'     => (float) $item->precio,
                'costo'      => (float) $item->costo,
                'stock_depo' => (int)   $item->stock_depo,
            ];
        }

        // Limpia el input (sin disparar updatedSearch, así la grilla queda visible)
        $this->search = '';
        $this->dispatch('focus-search');
    }

    /**
     * Reconstruye un carrito guardado en el navegador (por ejemplo tras recargar la página),
     * revalidando cada línea contra la base: existencia, stock y precio mínimo permitido.
     */
    public function restoreCart(array $saved, mixed $clienteId = null, mixed $depositoId = null): void
    {
        if (!empty($this->cart) || empty($saved)) return;

        if ($depositoId !== null && collect($this->depositos)->contains(fn ($d) => (string) $d->deponr === (string) $depositoId)) {
            $this->depositoId = $depositoId;
        }

        if ($clienteId !== null) {
            $cliente = collect($this->clientes)->first(fn ($c) => (string) $c->custnr === (string) $clienteId);
            if ($cliente) {
                $this->clienteId   = $cliente->custnr;
                $this->clienteName = $cliente->custname;
                $this->dispatch('clienteActualizado', clienteId: $cliente->custnr, clienteName: $cliente->custname, clienteRuc: $cliente->ruc ?? '');
            }
        }

        $user    = auth()->user();
        $permitirSinStock = $user?->empresa?->permitir_venta_sin_stock ?? false;
        $nivel   = (int) ($user?->precio_minimo_permitido ?? 3);
        $nivel   = in_array($nivel, [1, 2, 3], true) ? $nivel : 3;

        $cart = [];
        $quitados = 0;
        $ajustados = 0;

        foreach (array_slice($saved, 0, 200) as $line) {
            $code = is_array($line) ? (string) ($line['item'] ?? '') : '';
            if ($code === '') continue;

            $row = DB::connection('delphi')->table('items')
                ->where('item', $code)
                ->selectRaw(
                    'item, descr, costo, precio1, precio2, precio3, unit, pack, COALESCE((SELECT qty FROM itemsdepo WHERE itemsdepo.item = items.item AND itemsdepo.depo = ?), 0) AS stock_depo',
                    [$this->depositoId]
                )
                ->first();

            if (!$row) { $quitados++; continue; }

            // Producto por metro: se guarda en cajas cerradas y se recalculan los metros con el pack actual
            $pack = (float) ($row->pack ?? 0);
            if ($this->ventaPorMedida() && self::esMetro($row->unit) && $pack > 0) {
                $cajas = max(1, (int) ($line['cajas'] ?? ceil((float) ($line['qty'] ?? 1) / $pack)));
                $stock = (float) $row->stock_depo;
                if (!$permitirSinStock) {
                    $maxCajas = (int) floor(round($stock / $pack, 6));
                    if ($maxCajas <= 0) { $quitados++; continue; }
                    if ($cajas > $maxCajas) { $cajas = $maxCajas; $ajustados++; }
                }
                $minimo = (float) $row->{'precio' . $nivel};
                $precioGuardado = (float) ($line['precio'] ?? $row->precio3);
                $precio = max($minimo, $precioGuardado);
                if ($precio !== $precioGuardado) $ajustados++;
                $cart[] = $this->lineaMetro($row, $cajas, $pack, $precio, $stock);
                continue;
            }

            $qty   = max(1, (int) ($line['qty'] ?? 1));
            $stock = (int) $row->stock_depo;

            if (!$permitirSinStock) {
                if ($stock <= 0) { $quitados++; continue; }
                if ($qty > $stock) { $qty = $stock; $ajustados++; }
            }

            $minimo = (float) $row->{'precio' . $nivel};
            $precioGuardado = (float) ($line['precio'] ?? $row->precio3);
            $precio = max($minimo, $precioGuardado);
            if ($precio !== $precioGuardado) $ajustados++;

            $cart[] = [
                'item'       => $row->item,
                'descr'      => $row->descr,
                'qty'        => $qty,
                'precio'     => $precio,
                'costo'      => (float) $row->costo,
                'stock_depo' => $stock,
            ];
        }

        if (empty($cart)) return;

        $this->cart = $cart;

        $detalle = [];
        if ($quitados)  $detalle[] = "{$quitados} producto(s) ya no estaban disponibles";
        if ($ajustados) $detalle[] = "{$ajustados} línea(s) se ajustaron por stock o precio";

        Notification::make()
            ->title('Carrito recuperado')
            ->body(count($cart) . ' producto(s) restaurados.' . ($detalle ? ' ' . implode('; ', $detalle) . '.' : ''))
            ->info()
            ->send();
    }

    /**
     * Deja la venta actual en espera (el navegador ya guardó una copia): limpia carrito y cliente.
     */
    public function parkCart(): void
    {
        $this->cart = [];

        $ocasional = collect($this->clientes)->first(fn ($c) =>
            stripos(trim($c->custname ?? ''), 'OCASIONAL') !== false
        ) ?? ($this->clientes[0] ?? null);

        if ($ocasional) {
            $this->clienteId   = $ocasional->custnr;
            $this->clienteName = $ocasional->custname;
            $this->dispatch('clienteActualizado', clienteId: $ocasional->custnr, clienteName: $ocasional->custname, clienteRuc: $ocasional->ruc ?? '');
        }

        $this->showPaymentModal = false;

        Notification::make()->title('Venta guardada en espera')->success()->send();
    }

    public function updateQty(int $index, mixed $qty): void
    {
        if (!isset($this->cart[$index])) return;
        if ($this->ventaPorMedida()) { $this->editarMedida($index); return; }
        $this->cart[$index]['qty'] = max(1, (int) $qty);
    }

    public function updateCartItem(int $index, int $qty, float $precio): void
    {
        if (!isset($this->cart[$index])) return;
        if ($this->ventaPorMedida()) { $this->editarMedida($index); return; }
        $this->cart[$index]['qty']    = max(1, $qty);
        $this->cart[$index]['precio'] = max(0, $precio);
    }

    public function validateAndUpdateCartItem(int $index, int $qty, float $precio): void
    {
        if (!isset($this->cart[$index])) return;
        if ($this->ventaPorMedida()) { $this->editarMedida($index); return; }

        // Obtener el item de la BD para verificar sus precios
        $item = DB::connection('delphi')
            ->table('items')
            ->where('item', $this->cart[$index]['item'])
            ->select('precio1', 'precio2', 'precio3')
            ->first();

        if (!$item) {
            Notification::make()->title('Error')->body('Producto no encontrado')->danger()->send();
            return;
        }

        // Obtener el nivel de precio mínimo permitido del usuario (default 3)
        $precioMinimoPermitido = auth()->user()?->precio_minimo_permitido ?? 3;

        // Mapear el nivel a los precios disponibles: 1->precio1, 2->precio2, 3->precio3
        $preciosPermitidos = [
            1 => $item->precio1,
            2 => $item->precio2,
            3 => $item->precio3,
        ];

        $precioMinimo = $preciosPermitidos[$precioMinimoPermitido];

        // Validar que el precio ingresado no sea menor que el permitido
        if ($precio < $precioMinimo) {
            Notification::make()
                ->title('Precio no permitido')
                ->body("Este usuario solo puede vender a partir de Gs. " . number_format($precioMinimo, 0, ',', '.') . " (Precio $precioMinimoPermitido)")
                ->warning()
                ->send();
            return;
        }

        // Si es válido, actualizar el carrito
        $this->cart[$index]['qty']    = max(1, $qty);
        $this->cart[$index]['precio'] = max($precioMinimo, $precio);
    }

    // ─────────────── Cantidad y precio en cada producto (venta por metro) ───────────────

    /** Valores de items.unit que significan "se vende por metro" (en Delphi: «Metro»). */
    public const UNIDADES_METRO = ['METRO', 'METROS', 'M', 'M2', 'M²', 'MT', 'MTS'];

    public static function esMetro(?string $unit): bool
    {
        return in_array(mb_strtoupper(trim((string) $unit)), self::UNIDADES_METRO, true);
    }

    public function ventaPorMedida(): bool
    {
        return (bool) (auth()->user()?->empresa?->venta_por_medida ?? false);
    }

    /** Precios que este usuario puede usar (desde su precio mínimo permitido hacia arriba), sin repetir ni ceros. */
    private function preciosPermitidos(object $row): array
    {
        $nivel = (int) (auth()->user()?->precio_minimo_permitido ?? 3);
        $nivel = in_array($nivel, [1, 2, 3], true) ? $nivel : 3;
        $precios = [];
        foreach ([3, 2, 1] as $n) {
            $p = (float) $row->{'precio' . $n};
            if ($p > 0 && $p >= (float) $row->{'precio' . $nivel} && !in_array($p, $precios, true)) {
                $precios['Precio ' . $n] = $p;
            }
        }

        return ['minimo' => (float) $row->{'precio' . $nivel}, 'nivel' => $nivel, 'lista' => $precios];
    }

    private function filaMedida(string $item): ?object
    {
        return DB::connection('delphi')->table('items')
            ->select('item', 'descr', 'costo', 'precio1', 'precio2', 'precio3', 'unit', 'pack')
            ->selectRaw('COALESCE((SELECT qty FROM itemsdepo WHERE itemsdepo.item = items.item AND itemsdepo.depo = ?), 0) AS stock_depo', [$this->depositoId])
            ->where('item', $item)->first();
    }

    private function lineaMetro(object $row, int $cajas, float $pack, float $precio, float $stock): array
    {
        return [
            'item'       => $row->item,
            'descr'      => $row->descr,
            'qty'        => round($cajas * $pack, 4),   // en Delphi la venta va en metros
            'precio'     => $precio,                    // precio por metro
            'costo'      => (float) $row->costo,
            'stock_depo' => $stock,
            'cajas'      => $cajas,
            'pack'       => $pack,
        ];
    }

    /** Abre la ventana de cantidad y precio para un producto (si ya está en el carrito, para corregir esa línea). */
    public function abrirMedida(string $item, ?int $index = null): void
    {
        if ($item === '' || strlen($item) > 20) {
            return;
        }
        $row = $this->filaMedida($item);
        if (!$row) {
            return;
        }

        $metro = self::esMetro($row->unit);
        $pack  = (float) ($row->pack ?? 0);
        if ($metro && $pack <= 0) {
            Notification::make()->title('Falta cargar los metros por caja')
                ->body("{$row->descr} se vende por metro pero no tiene los metros por caja (pack). Cargalo en Productos → Unidad de venta.")
                ->warning()->persistent()->send();
            return;
        }

        $index ??= collect($this->cart)->search(fn ($c) => $c['item'] === $item);
        $linea = $index !== false && isset($this->cart[$index]) && $this->cart[$index]['item'] === $item ? $this->cart[$index] : null;
        $precios = $this->preciosPermitidos($row);

        $this->medida = [
            'item'     => $row->item,
            'descr'    => $row->descr,
            'metro'    => $metro,
            'pack'     => $pack,
            'stock'    => (float) $row->stock_depo,
            'sinStock' => (bool) (auth()->user()?->empresa?->permitir_venta_sin_stock ?? false),
            'precio'   => $linea ? (float) $linea['precio'] : (float) $row->precio3,
            'minimo'   => $precios['minimo'],
            'precios'  => $precios['lista'],
            'cantidad' => $linea ? ($metro ? (int) ($linea['cajas'] ?? ceil($linea['qty'] / $pack)) : (float) $linea['qty']) : null,
            'index'    => $linea ? (int) $index : null,
        ];
    }

    public function editarMedida(int $index): void
    {
        if (isset($this->cart[$index])) {
            $this->abrirMedida($this->cart[$index]['item'], $index);
        }
    }

    public function cerrarMedida(): void
    {
        $this->medida = null;
        $this->dispatch('focus-search');
    }

    /** Agrega (o corrige) la línea: $cantidad son cajas en los productos por metro y unidades en los demás. */
    public function confirmarMedida(mixed $cantidad, mixed $precio): void
    {
        $m = $this->medida;
        if (!$m) {
            return;
        }
        $row = $this->filaMedida($m['item']);
        if (!$row) {
            $this->medida = null;
            return;
        }

        $precio  = round((float) $precio, 4);
        $precios = $this->preciosPermitidos($row);
        if ($precio <= 0 || $precio < $precios['minimo']) {
            Notification::make()->title('Precio no permitido')
                ->body('Este usuario puede vender desde Gs. ' . number_format($precios['minimo'], 0, ',', '.') . " (Precio {$precios['nivel']}).")
                ->warning()->send();
            return;
        }

        $sinStock = (bool) (auth()->user()?->empresa?->permitir_venta_sin_stock ?? false);
        $stock    = (float) $row->stock_depo;
        $pack     = (float) ($row->pack ?? 0);

        if (self::esMetro($row->unit) && $pack > 0) {
            $cajas = (int) round((float) $cantidad);
            if ($cajas < 1 || $cajas > 99999) {
                Notification::make()->title('Cargá al menos una caja')->warning()->send();
                return;
            }
            $linea = $this->lineaMetro($row, $cajas, $pack, $precio, $stock);
            if (!$sinStock && $linea['qty'] > $stock + 0.0001) {
                $max = max(0, (int) floor(round($stock / $pack, 6)));
                Notification::make()->title('Stock insuficiente')
                    ->body("Hay " . self::numero($stock) . " m² de {$row->descr}: alcanza para {$max} caja(s) cerrada(s).")
                    ->warning()->send();
                return;
            }
        } else {
            $qty = (int) round((float) $cantidad);
            if ($qty < 1 || $qty > 99999) {
                Notification::make()->title('La cantidad debe ser al menos 1')->warning()->send();
                return;
            }
            if (!$sinStock && $qty > $stock) {
                Notification::make()->title('Stock insuficiente')
                    ->body("Solo hay " . self::numero($stock) . " de {$row->descr} disponibles.")->warning()->send();
                return;
            }
            $linea = ['item' => $row->item, 'descr' => $row->descr, 'qty' => $qty, 'precio' => $precio,
                'costo' => (float) $row->costo, 'stock_depo' => (int) $stock];
        }

        $index = $m['index'];
        if ($index === null || !isset($this->cart[$index]) || $this->cart[$index]['item'] !== $row->item) {
            $index = collect($this->cart)->search(fn ($c) => $c['item'] === $row->item);
        }
        if ($index !== false && $index !== null) {
            $this->cart[$index] = $linea;
        } else {
            $this->cart[] = $linea;
        }

        $this->medida = null;
        $this->search = '';
        $this->dispatch('focus-search');
    }

    /** 46.4 → "46,4"; 90 → "90". */
    public static function numero(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, ',', '.'), '0'), ',');
    }

    public function removeFromCart(int $index): void
    {
        array_splice($this->cart, $index, 1);
        $this->cart = array_values($this->cart);
        $this->dispatch('focus-search');
    }

    public function getCartTotal(): float
    {
        return (float) collect($this->cart)->sum(fn($i) => $i['precio'] * $i['qty']);
    }

    public function getCartCosto(): float
    {
        return (float) collect($this->cart)->sum(fn($i) => $i['costo'] * $i['qty']);
    }

    public function openPaymentModal(): void
    {
        if (empty($this->cart)) return;

        if ($problemas = $this->problemasFactura()) {
            Notification::make()->title('No se puede hacer factura')->body(implode(' ', $problemas))->danger()->persistent()->send();
            return;
        }

        // Si no hay módulo de caja, procesar venta directamente
        $moduloCajaEnabled = auth()->user()?->empresa?->modulo_caja_enabled ?? true;
        if (!$moduloCajaEnabled) {
            $this->confirmSale();
            return;
        }

        $this->amountReceived   = $this->getCartTotal();
        $this->amountQr         = 0;
        $this->showPaymentModal = true;
        $this->dispatch('focus-amount');
    }

    public function closePaymentModal(): void
    {
        $this->showPaymentModal = false;
        $this->amountQr         = 0;
        $this->lastInvoiceNumber = null;
        $this->lastFactura       = null;
        $this->lastTotal         = 0;
        $this->lastReceived      = 0;
        $this->dispatch('focus-search');
    }

    public function openNewClienteModal(): void
    {
        $this->showNewClienteModal = true;
        $this->rucNombreConsultado = '';
        $this->newClienteName = '';
        $this->newClienteNacionalidad = '';
        $this->newClienteDireccion = '';
        $this->newClienteTelefono = '';
        $this->newClienteEmail = '';
        $this->newClienteRuc = '';
        $this->newClienteIdentidad = '';
    }

    public function openEditClienteModal(): void
    {
        if (!$this->clienteId) {
            Notification::make()->title('Selecciona un cliente primero')->warning()->send();
            return;
        }

        $cliente = DB::connection('delphi')
            ->table('cliente')
            ->where('custnr', $this->clienteId)
            ->first();

        if ($cliente) {
            $this->showNewClienteModal = true;
            $this->newClienteName = $cliente->custname ?? '';
            $this->newClienteNacionalidad = $cliente->pais ?? '';
            $this->newClienteDireccion = $cliente->addr ?? '';
            $this->newClienteTelefono = $cliente->telef1 ?? '';
            $this->newClienteEmail = $cliente->email ?? '';
            $this->newClienteRuc = $cliente->ruc ?? '';
            $this->newClienteIdentidad = $cliente->identidad ?? '';
            $this->editingClienteId = $this->clienteId;
        }
    }

    public function closeNewClienteModal(): void
    {
        $this->showNewClienteModal = false;
        $this->editingClienteId = null;
        $this->newClienteName = '';
        $this->newClienteNacionalidad = '';
        $this->newClienteDireccion = '';
        $this->newClienteTelefono = '';
        $this->newClienteEmail = '';
        $this->newClienteRuc = '';
        $this->newClienteIdentidad = '';
    }

    public function saveNewCliente(): void
    {
        if (empty(trim($this->newClienteName))) {
            Notification::make()->title('Nombre requerido')->danger()->send();
            return;
        }

        // RUC con guion: se valida el dígito verificador y se guarda normalizado; sin guion es cédula
        $ruc = trim($this->newClienteRuc);
        if ($ruc !== '' && \App\Support\Ruc::pareceRuc($ruc)) {
            $normal = \App\Support\Ruc::normalizar($ruc);
            if (!$normal) {
                Notification::make()->title('RUC inválido')->body(\App\Support\Ruc::MENSAJE)->danger()->send();
                return;
            }
            $this->newClienteRuc = $normal;
        }
        if ($this->newClienteRuc !== '' && empty($this->editingClienteId)
            && ($otro = (new \App\Services\Terceros\RegistroCliente)->conDocumento($this->newClienteRuc))) {
            Notification::make()->title('Ese cliente ya está registrado')->body("{$otro->custname} (código {$otro->custnr}) tiene ese documento.")->warning()->send();
            return;
        }

        try {
            if (!empty($this->editingClienteId)) {
                // UPDATE cliente existente
                $newClienteCode = $this->editingClienteId;
                DB::connection('delphi')->table('cliente')
                    ->where('custnr', $newClienteCode)
                    ->update([
                        'custname'  => $this->newClienteName,
                        'email'     => $this->newClienteEmail ?: null,
                        'pais'      => $this->newClienteNacionalidad ?: null,
                        'addr'      => $this->newClienteDireccion ?: null,
                        'telef1'    => $this->newClienteTelefono ?: null,
                        'ruc'       => $this->newClienteRuc ?: null,
                        'identidad' => $this->newClienteIdentidad ?: null,
                    ]);

                Notification::make()->title('Cliente actualizado correctamente')->success()->send();
            } else {
                // INSERT nuevo cliente
                $newClienteCode = (new \App\Services\Terceros\RegistroCliente)->siguienteCodigo();

                DB::connection('delphi')->table('cliente')->insert([
                    'custname' => $this->newClienteName,
                    'custnr'   => $newClienteCode,
                    'email'    => $this->newClienteEmail ?: null,
                    'pais'     => $this->newClienteNacionalidad ?: null,
                    'addr'     => $this->newClienteDireccion ?: null,
                    'telef1'   => $this->newClienteTelefono ?: null,
                    'ruc'      => $this->newClienteRuc ?: null,
                    'identidad'=> $this->newClienteIdentidad ?: null,
                ]);

                Notification::make()->title('Cliente registrado correctamente')->success()->send();
            }

            // Limpiar el modo edición INMEDIATAMENTE después de la operación
            $this->editingClienteId = null;

            // Recargar la lista de clientes
            $this->clientes = DB::connection('delphi')
                ->table('cliente')
                ->select('custnr', 'custname', 'ruc', 'email')
                ->orderBy('custname')
                ->get()
                ->map(fn ($c) => (object)[
                    'custnr'   => $c->custnr,
                    'custname' => mb_convert_encoding((string)($c->custname ?? ''), 'UTF-8', 'UTF-8'),
                    'ruc'      => (string)($c->ruc ?? ''),
                    'email'    => (string)($c->email ?? ''),
                ])
                ->toArray();

            // Buscar y seleccionar el cliente
            $newCliente = collect($this->clientes)->first(fn ($c) =>
                (string)$c->custnr === (string)$newClienteCode
            );

            if ($newCliente) {
                $this->clienteId = $newCliente->custnr;
                $this->clienteName = $newCliente->custname;
            }
            $this->comprobanteManual = false;
            $this->comprobanteSegunCliente();

            $this->showNewClienteModal = false;
            $this->dispatch(
                'clienteActualizado',
                clienteId: $newClienteCode,
                clienteName: $newCliente->custname ?? $this->newClienteName,
                clienteRuc: $newCliente->ruc ?? $this->newClienteRuc,
            );

            // Recargar los datos del cliente para que se vean los cambios si se abre el modal nuevamente
            $clienteActualizado = DB::connection('delphi')
                ->table('cliente')
                ->where('custnr', $newClienteCode)
                ->first();

            if ($clienteActualizado) {
                $this->newClienteName = $clienteActualizado->custname ?? '';
                $this->newClienteNacionalidad = $clienteActualizado->pais ?? '';
                $this->newClienteDireccion = $clienteActualizado->addr ?? '';
                $this->newClienteTelefono = $clienteActualizado->telef1 ?? '';
                $this->newClienteEmail = $clienteActualizado->email ?? '';
                $this->newClienteRuc = $clienteActualizado->ruc ?? '';
                $this->newClienteIdentidad = $clienteActualizado->identidad ?? '';
            } else {
                // Si no se encuentra el cliente, limpiar los campos
                $this->newClienteName = '';
                $this->newClienteNacionalidad = '';
                $this->newClienteDireccion = '';
                $this->newClienteTelefono = '';
                $this->newClienteEmail = '';
                $this->newClienteRuc = '';
                $this->newClienteIdentidad = '';
            }
        } catch (\Exception $e) {
            Notification::make()->title('Error al registrar cliente')->body($e->getMessage())->danger()->send();
        }
    }

    public function confirmSale(): void
    {
        if (empty($this->cart)) return;

        // Se vuelve a validar en el servidor: con factura el cliente necesita RUC válido
        if ($problemas = $this->problemasFactura()) {
            Notification::make()->title('No se puede hacer factura')->body(implode(' ', $problemas))->danger()->persistent()->send();
            return;
        }
        $conFactura = $this->comprobante === 'factura';
        $this->lastFactura = null;

        $total      = $this->getCartTotal();
        $ctotal     = $this->getCartCosto();
        $paygs      = $this->paymentMethod === 'efectivo'                           ? $total : 0;
        $paytr      = in_array($this->paymentMethod, ['transferencia', 'qr'])       ? $total : 0;
        $paytj      = $this->paymentMethod === 'tarjeta'                            ? $total : 0;
        $cart       = $this->cart;
        $depositoId = $this->depositoId;
        $cajeroId   = $this->cajeroId;
        $clienteId  = $this->clienteId;
        $moduloCajaEnabled = auth()->user()?->empresa?->modulo_caja_enabled ?? true;

        try {
            $invnr = null;
            DB::connection('delphi')->transaction(function () use (
                $total, $ctotal, $paygs, $paytr, $paytj,
                $cart, $depositoId, $cajeroId, $clienteId, $moduloCajaEnabled, &$invnr
            ) {
                $hoy = today()->toDateString();
                $hora = now()->format('H:i:s');

                // 1. Cabecera de factura
                DB::connection('delphi')->table('invo1')->insert([
                    'total'       => $total,
                    'totalv'      => $total,
                    'ctotal'      => $ctotal,
                    'flag'        => '4',
                    'fecha'       => $hoy,
                    'hora'        => $hora,
                    'pernr'       => $cajeroId,
                    'custnr'      => $clienteId,
                    'depo'        => $depositoId,
                    'saldo'       => 0,
                    'sta_num'     => '01',
                    'sucursal_id' => 1,
                ]);

                // 2. Recuperar invnr como string (tiene ceros adelante, generado por trigger)
                $invnr = DB::connection('delphi')
                    ->table('invo1')
                    ->where('fecha',   $hoy)
                    ->where('hora',    $hora)
                    ->where('pernr',   $cajeroId)
                    ->where('custnr',  $clienteId)
                    ->where('total',   $total)
                    ->orderByRaw('invnr DESC')
                    ->value('invnr');

                // 3. Detalle de factura (invnr como string)
                foreach ($cart as $item) {
                    DB::connection('delphi')->table('invo2')->insert([
                        'invnr'  => (string) $invnr,
                        'item'   => $item['item'],
                        'descr'  => $item['descr'],
                        'depo'   => $depositoId,
                        'qty'    => $item['qty'],
                        'precio' => $item['precio'],
                        'costo'  => $item['costo'],
                        'flag'   => '3',
                        'fecha'  => $hoy,
                    ]);
                }

                // 4. Descontar stock en items e itemsdepo
                foreach ($cart as $item) {
                    DB::connection('delphi')->table('items')
                        ->where('item', $item['item'])
                        ->decrement('stock', $item['qty']);

                    DB::connection('delphi')->table('itemsdepo')
                        ->where('item', $item['item'])
                        ->where('depo', $depositoId)
                        ->decrement('qty', $item['qty']);
                }

                // 5. Registrar movimiento de caja SOLO SI MÓDULO ACTIVADO
                if ($moduloCajaEnabled) {
                    DB::connection('delphi')->table('cajareg')->insert([
                        'fecha'       => $hoy,
                        'totalus'     => $total,
                        'total'       => $total,
                        'paygs'       => $paygs,
                        'paytr'       => $paytr,
                        'paytj'       => $paytj,
                        'ctotal'      => $ctotal,
                        'sta_num'     => '01',
                        'op'          => 'PC',
                        'flag'        => 1,
                        'tipo_moneda' => 'GS',
                    ]);

                    // 6. Obtener cajanr solo si cajareg fue creado
                    $nro    = DB::connection('delphi')->getPdo()->lastInsertId();
                    $cajanr = DB::connection('delphi')
                        ->table('cajareg')
                        ->where('nro', $nro)
                        ->value('cajanr');

                    DB::connection('delphi')->table('invo1')
                        ->where('invnr', $invnr)
                        ->update(['cajanr' => $cajanr]);
                }
            });

            // Guardar datos de la venta para ofrecer la impresión del ticket
            $this->lastTotal         = $total;
            $this->lastPaymentMethod = $moduloCajaEnabled ? $this->paymentMethod : 'pendiente';
            $this->lastReceived      = $moduloCajaEnabled && $this->paymentMethod === 'efectivo' && $this->amountReceived > 0
                ? (float) $this->amountReceived
                : $total;
            $this->lastInvoiceNumber = $invnr;

            // Catálogo sin módulo de caja: no hubo modal de cobro, así que se abre el aviso de "venta registrada" para imprimir el ticket
            if (!$moduloCajaEnabled && $this->esCatalogo()) {
                $this->showPaymentModal = true;
            }

            $this->cart             = [];
            $this->search           = '';
            $this->searchResults    = [];
            $this->dispatch('focus-search');

            if ($conFactura && $invnr) {
                $this->emitirFactura((string) $invnr);
            } else {
                Notification::make()->title('Venta registrada correctamente')->success()->send();
            }
            $this->comprobanteManual = false;
            $this->comprobanteSegunCliente();

        } catch (\Throwable $e) {
            Notification::make()
                ->title('Error al registrar la venta')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    /** La venta ya quedó guardada: se envía la factura. Si falla, la venta sigue y se reintenta desde Facturas electrónicas. */
    private function emitirFactura(string $invnr): void
    {
        try {
            $f = $this->facturacion()->emitir($invnr, auth()->user());
        } catch (\Throwable $e) {
            report($e);
            Notification::make()->title('Venta registrada, pero la factura no se envió')
                ->body($e->getMessage() . ' Podés reintentar en Ventas → Facturas electrónicas.')->warning()->persistent()->send();
            return;
        }

        $this->lastFactura = ['id' => $f->id, 'numero' => $f->numero, 'estado' => $f->estado, 'cdc' => $f->cdc,
            'kude' => $f->cdc ? route('factura.kude', $f) : null, 'mensaje' => $f->respuesta_mensaje];

        if ($f->estado === 'RECEIVED') {
            Notification::make()->title("Factura {$f->numero} enviada")->body('SIFEN la aprueba en unos minutos; el estado se ve en Facturas electrónicas.')->success()
                ->actions([\Filament\Notifications\Actions\Action::make('imprimir')->label('Imprimir factura')->button()->url(route('factura.kude', $f), true)])
                ->send();
        } elseif ($f->estado === 'SIN_CONFIRMAR') {
            Notification::make()->title('Venta registrada; la factura quedó sin confirmar')
                ->body('No hubo respuesta del servicio de facturación. Se reintenta sola con el mismo número.')->warning()->persistent()->send();
        } else {
            Notification::make()->title('Venta registrada, pero la factura fue rechazada')
                ->body(($f->respuesta_mensaje ?: 'Error del servicio de facturación.') . ' Corregí y reintentá en Ventas → Facturas electrónicas.')->danger()->persistent()->send();
        }
    }

    public static function canAccess(): bool
    {
        return self::userHasAcceso('ventas');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return self::canAccess();
    }
}
