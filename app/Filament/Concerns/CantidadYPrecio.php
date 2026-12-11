<?php

namespace App\Filament\Concerns;

use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;

/**
 * Ventana de cantidad y precio (partials/pos-medida) compartida por Ventas (PosPage) y Presupuestos.
 * Productos con unidad Metro (si la empresa vende por metro): se cargan m² y se vende por caja cerrada
 * (items.pack = m² por caja); la línea queda en metros (qty = cajas × pack) con el precio por m².
 * El componente necesita las propiedades $cart y $depositoId.
 */
trait CantidadYPrecio
{
    public ?array $medida = null;

    /** ¿Los productos con unidad Metro se venden por caja cerrada? */
    abstract protected function medidaPorMetro(): bool;

    /** ¿Se bloquea si no hay stock? (en un presupuesto no) */
    abstract protected function medidaControlaStock(): bool;

    /** Después de agregar o cerrar la ventana. */
    abstract protected function despuesDeMedida(): void;

    protected function medidaAccion(): string
    {
        return 'Agregar a la venta';
    }

    /** Valores de items.unit que significan "se vende por metro" (en Delphi: «Metro»). */
    public const UNIDADES_METRO = ['METRO', 'METROS', 'M', 'M2', 'M²', 'MT', 'MTS'];

    public static function esMetro(?string $unit): bool
    {
        return in_array(mb_strtoupper(trim((string) $unit)), self::UNIDADES_METRO, true);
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

        $metro = $this->medidaPorMetro() && self::esMetro($row->unit);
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
            'sinStock' => !$this->medidaControlaStock(),
            'accion'   => $this->medidaAccion(),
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
        $this->despuesDeMedida();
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

        $sinStock = !$this->medidaControlaStock();
        $stock    = (float) $row->stock_depo;
        $pack     = (float) ($row->pack ?? 0);

        if ($this->medidaPorMetro() && self::esMetro($row->unit) && $pack > 0) {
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
        $this->despuesDeMedida();
    }

    /** 46.4 → "46,4"; 90 → "90". */
    public static function numero(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, ',', '.'), '0'), ',');
    }
}
