{{-- Baja el PDF apenas se abre el detalle, así "Compartir PDF" abre el menú de compartir en el mismo toque. --}}
<div class="hidden" x-data x-init="window.precargarPdf && window.precargarPdf(@js($url), @js($nombre)).catch(() => {})"></div>
