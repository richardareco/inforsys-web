<?php

namespace App\Http\Controllers;

use App\Models\ItemImage;

class ItemImageController extends Controller
{
    /**
     * Foto de un producto: la indicada por su nro (itemsimage.nro) o, sin nro, la principal (la de menor nro).
     *
     * Con nro la URL es de esa foto y nunca cambia: el navegador la guarda un día. Sin nro la foto principal puede
     * cambiar (se cargó otra, se eliminó la primera): el navegador la guarda pero pregunta cada vez con la ETag
     * (nro de la foto principal) y, si no cambió, recibe un 304 sin la imagen.
     */
    public function show($item, $nro = null)
    {
        if ($nro !== null && !ctype_digit((string) $nro)) {
            return response('', 404);
        }

        $principal = $nro === null;
        if ($principal) {
            $nro = ItemImage::where('item', $item)->whereNotNull('image')->min('nro');
            if ($nro === null) {
                return response('', 404)->header('Cache-Control', 'no-cache');
            }
        }

        $etag = '"' . md5($item . '|' . $nro) . '"';
        $cache = $principal ? 'private, no-cache' : 'private, max-age=86400';
        if (trim((string) request()->header('If-None-Match')) === $etag) {
            return response('', 304)->header('ETag', $etag)->header('Cache-Control', $cache);
        }

        $image = ItemImage::where('item', $item)->where('nro', (int) $nro)->first();

        if (!$image || empty($image->image)) {
            return response('', 404);
        }

        // Detectar tipo MIME
        $mimeType = 'image/jpeg';
        $firstBytes = substr($image->image, 0, 4);

        if (str_starts_with($firstBytes, "\x89PNG")) {
            $mimeType = 'image/png';
        } elseif (str_starts_with($firstBytes, "GIF")) {
            $mimeType = 'image/gif';
        } elseif ($firstBytes === 'RIFF' && substr($image->image, 8, 4) === 'WEBP') {
            $mimeType = 'image/webp';
        }

        return response($image->image)
            ->header('Content-Type', $mimeType)
            ->header('X-Content-Type-Options', 'nosniff')
            ->header('ETag', $etag)
            ->header('Cache-Control', $cache);
    }
}
