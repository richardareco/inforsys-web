<?php

namespace App\Http\Controllers;

use App\Models\EcomConfig;
use App\Models\TiendaPedido;
use App\Services\Tienda\PedidosTienda;
use App\Services\WhatsApp\ReglaDeNegocio;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Throwable;

/** Tienda online pública: el cliente envía su pedido (queda pendiente en el sistema) y ve su confirmación. */
class TiendaPedidoController extends Controller
{
    /** Pedidos registrados por persona (IP): frena robots y envíos repetidos sin castigar a quien se equivoca en un dato. */
    private const LIMITES = [['m', 3, 60], ['h', 15, 3600]];

    private function tienda(string $slug): ?EcomConfig
    {
        return EcomConfig::with('empresa')->where('slug', $slug)->where('activo', true)->first();
    }

    private function error(string $mensaje, int $codigo = 422): JsonResponse
    {
        return response()->json(['ok' => false, 'error' => $mensaje], $codigo);
    }

    public function store(Request $request, string $slug): JsonResponse
    {
        // La tienda no usa sesión ni token CSRF: solo se aceptan envíos desde la propia página
        $origen = $request->headers->get('Origin');
        if ($origen !== null && parse_url($origen, PHP_URL_HOST) !== $request->getHost()) {
            return $this->error('Origen no permitido.', 403);
        }

        $t = $this->tienda($slug);
        if (!$t || !$t->generaPedidos()) {
            return $this->error('Esta tienda no recibe pedidos en línea.', 404);
        }

        // Campo trampa: los robots lo completan, las personas no lo ven. Se responde como si nada para no darles pistas.
        if (trim((string) $request->input('web', '')) !== '') {
            return response()->json(['ok' => true, 'url' => $t->urlPublica()]);
        }

        $v = Validator::make($request->all(), [
            'nombre'            => ['required', 'string', 'min:3', 'max:100'],
            'telefono'          => ['required', 'string', 'max:30', 'regex:/^[0-9+()\s-]+$/'],
            'ruc'               => ['nullable', 'string', 'max:20', 'regex:/^[0-9A-Za-z.\-]+$/'],
            'entrega_tipo'      => ['required', 'in:retiro,envio'],
            'direccion_entrega' => ['nullable', 'required_if:entrega_tipo,envio', 'string', 'max:200'],
            'forma_pago'        => ['required', 'in:' . implode(',', array_keys(PedidosTienda::FORMAS_PAGO_CLIENTE))],
            'observacion'       => ['nullable', 'string', 'max:300'],
            'items'             => ['required', 'array', 'min:1', 'max:' . PedidosTienda::MAX_PRODUCTOS],
            'items.*.c'         => ['required', 'string', 'max:60'],
            'items.*.q'         => ['required', 'integer', 'min:1', 'max:' . PedidosTienda::MAX_CANTIDAD],
        ], [
            'nombre.required' => 'Escribí tu nombre.',
            'nombre.min' => 'Escribí tu nombre completo.',
            'telefono.required' => 'Escribí tu teléfono o WhatsApp para que podamos contactarte.',
            'telefono.regex' => 'El teléfono solo puede tener números.',
            'ruc.regex' => 'El RUC o CI no es válido.',
            'direccion_entrega.required_if' => 'Indicá la dirección de entrega.',
            'forma_pago.*' => 'Elegí cómo vas a pagar.',
            'items.required' => 'Tu carrito está vacío.',
            'items.min' => 'Tu carrito está vacío.',
            'items.max' => 'El pedido admite hasta ' . PedidosTienda::MAX_PRODUCTOS . ' productos distintos.',
            'items.*' => 'Hay una cantidad inválida en tu carrito.',
        ]);
        if ($v->fails()) {
            return $this->error($v->errors()->first());
        }
        $d = $v->validated();

        $limpio = fn ($s) => trim(preg_replace('/\s+/u', ' ', strip_tags((string) $s)));
        $datos = [
            'nombre'            => $limpio($d['nombre']),
            'telefono'          => $limpio($d['telefono']),
            'ruc'               => $limpio($d['ruc'] ?? ''),
            'entrega_tipo'      => $d['entrega_tipo'],
            'direccion_entrega' => $limpio($d['direccion_entrega'] ?? ''),
            'forma_pago'        => $d['forma_pago'],
            'observacion'       => $limpio($d['observacion'] ?? ''),
        ];
        if (strlen(preg_replace('/\D+/', '', $datos['telefono'])) < 7) {
            return $this->error('Escribí un teléfono o WhatsApp válido para que podamos contactarte.');
        }

        $items = [];
        foreach ($d['items'] as $it) {
            $codigo = trim($it['c']);
            $items[$codigo] = min(PedidosTienda::MAX_CANTIDAD, ($items[$codigo] ?? 0) + (int) $it['q']);
        }

        foreach (self::LIMITES as [$clave, $max]) {
            if (RateLimiter::tooManyAttempts($clave . $request->ip(), $max)) {
                return $this->error('Enviaste varios pedidos seguidos. Esperá unos minutos e intentá de nuevo.', 429);
            }
        }

        try {
            $pedido = (new PedidosTienda)->crear($t, $datos, $items);
        } catch (ReglaDeNegocio $e) {
            return $this->error($e->getMessage());
        } catch (Throwable $e) {
            Log::error('Tienda pública: no se pudo registrar el pedido: ' . $e->getMessage());

            return $this->error('No pudimos registrar tu pedido. Intentá de nuevo en un momento.', 500);
        }

        foreach (self::LIMITES as [$clave, , $segundos]) {
            RateLimiter::hit($clave . $request->ip(), $segundos);
        }

        return response()->json(['ok' => true, 'codigo' => $pedido->codigo, 'url' => $t->urlPublica() . '/pedido/' . $pedido->token]);
    }

    /** Confirmación y seguimiento del pedido (se entra con el enlace privado que recibe el cliente). */
    public function ver(string $slug, string $token)
    {
        $t = $this->tienda($slug);
        $pedido = $t ? TiendaPedido::with('items')->where('empresa_id', $t->empresa_id)->where('token', $token)->first() : null;
        if (!$pedido) {
            return response()->view('tienda.no-disponible', [], 404);
        }

        return response()->view('tienda.pedido', ['t' => $t, 'pedido' => $pedido])->header('X-Robots-Tag', 'noindex');
    }
}
