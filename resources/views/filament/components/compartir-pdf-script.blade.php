{{--
    Compartir un PDF (venta, factura, presupuesto) como archivo: en el celular abre el menú de compartir del teléfono
    (WhatsApp, correo…) con el PDF adjunto; en una PC que no puede compartir archivos lo descarga y abre WhatsApp con
    el mensaje para adjuntarlo. Lo usan las acciones "Compartir PDF" (App\Support\CompartirPdf) con alpineClickHandler:
    el navegador solo permite compartir en el mismo toque, así que no puede pasar por el servidor de Livewire.
    El PDF queda guardado en memoria: si tardó en bajar y el navegador ya no deja compartir, el segundo toque es inmediato.
--}}
<script>
(() => {
    if (window.compartirPdf) return;
    const archivos = new Map();   // url → Promise<File>

    const avisar = (titulo, tipo = 'warning') => {
        try { new FilamentNotification().title(titulo)[tipo]().send(); } catch (e) { alert(titulo); }
    };

    window.precargarPdf = (url, nombre) => {
        if (!archivos.has(url)) {
            const p = fetch(url, { credentials: 'same-origin' })
                .then(r => {
                    if (!r.ok) throw new Error('HTTP ' + r.status);
                    if (!(r.headers.get('content-type') || '').includes('pdf')) throw new Error('No es un PDF');
                    return r.blob();
                })
                .then(b => new File([b], nombre || 'comprobante.pdf', { type: 'application/pdf' }));
            p.catch(() => archivos.delete(url));
            archivos.set(url, p);
        }
        return archivos.get(url);
    };

    const descargar = (file) => {
        const a = document.createElement('a');
        a.href = URL.createObjectURL(file);
        a.download = file.name;
        document.body.appendChild(a); a.click(); a.remove();
        setTimeout(() => URL.revokeObjectURL(a.href), 10000);
    };

    // cfg: { url, nombre, titulo, texto, whatsapp }
    window.compartirPdf = async (cfg) => {
        let file;
        try {
            file = await window.precargarPdf(cfg.url, cfg.nombre);
        } catch (e) {
            avisar('No se pudo preparar el PDF. Probá de nuevo.', 'danger');
            return;
        }
        if (navigator.canShare && navigator.canShare({ files: [file] })) {
            try {
                await navigator.share({ files: [file], title: cfg.titulo || file.name, text: cfg.texto || '' });
            } catch (e) {
                if (e && e.name === 'AbortError') return;                       // cerró el menú
                if (e && e.name === 'NotAllowedError') { avisar('El PDF ya está listo: tocá Compartir PDF de nuevo'); return; }
                avisar('No se pudo compartir el PDF.', 'danger');
            }
            return;
        }
        descargar(file);
        if (cfg.whatsapp) window.open(cfg.whatsapp, '_blank');
        avisar('PDF descargado: adjuntalo en el chat de WhatsApp', 'success');
    };
})();
</script>
