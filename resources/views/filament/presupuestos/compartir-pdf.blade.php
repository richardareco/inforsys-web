{{--
    "Compartir PDF" del detalle del presupuesto. En el celular abre el menú de compartir del teléfono con el PDF
    adjunto (WhatsApp, correo, etc.). El PDF se descarga apenas se abre la página para tenerlo listo al tocar el
    botón: el navegador solo deja compartir en el momento del toque. Si el navegador no puede compartir archivos
    (PC sin esa función), descarga el PDF y abre WhatsApp con el mensaje para adjuntarlo.
--}}
<div x-data="{
        cfg: @js($compartir),
        archivo: null,
        cargando: null,
        cargar() {
            this.cargando ??= fetch(this.cfg.url, { credentials: 'same-origin' })
                .then(r => { if (!r.ok) throw new Error(r.status); return r.blob(); })
                .then(b => this.archivo = new File([b], this.cfg.nombre, { type: 'application/pdf' }))
                .catch(e => { this.cargando = null; throw e; });
            return this.cargando;
        },
        avisar(titulo, tipo = 'warning') {
            new FilamentNotification().title(titulo)[tipo]().send();
        },
        descargar(file) {
            const a = document.createElement('a');
            a.href = URL.createObjectURL(file);
            a.download = file.name;
            document.body.appendChild(a); a.click(); a.remove();
            setTimeout(() => URL.revokeObjectURL(a.href), 10000);
        },
        async compartir() {
            try {
                const file = this.archivo ?? await this.cargar();
                if (navigator.canShare && navigator.canShare({ files: [file] })) {
                    await navigator.share({ files: [file], title: this.cfg.titulo, text: this.cfg.texto });
                    return;
                }
                this.descargar(file);
                window.open(this.cfg.whatsapp, '_blank');
                this.avisar('PDF descargado: adjuntalo en el chat de WhatsApp', 'success');
            } catch (e) {
                if (e?.name === 'AbortError') return;          // el usuario cerró el menú
                if (e?.name === 'NotAllowedError') { this.avisar('El PDF ya está listo: tocá Compartir PDF de nuevo'); return; }
                this.avisar('No se pudo preparar el PDF. Probá de nuevo.', 'danger');
            }
        },
    }"
    x-init="cargar().catch(() => {})"
    x-on:compartir-presupuesto-pdf.window="compartir()"
    class="hidden"></div>
