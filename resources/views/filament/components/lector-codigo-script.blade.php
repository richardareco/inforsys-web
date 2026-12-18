{{--
    Lector de código de barras con la cámara del celular, para cualquier formulario del panel (Productos → Código de Barra).
    window.leerCodigoBarras() abre la cámara y devuelve una promesa con el código leído (null si se cancela).
    Usa la misma librería y la misma configuración que el lector de Ventas (pos-page), que tiene el suyo propio.
--}}
<style>
    .lcb-back { position: fixed; inset: 0; z-index: 9999; background: rgba(15, 23, 42, .55); display: flex; align-items: center; justify-content: center; padding: 1rem; }
    .lcb-box { background: #fff; border-radius: 1.25rem; width: 100%; max-width: 480px; padding: 1.1rem; box-shadow: 0 25px 50px -12px rgba(0, 0, 0, .35); text-align: center; font-family: inherit; }
    .lcb-head { display: flex; align-items: flex-start; justify-content: space-between; gap: .75rem; text-align: left; margin-bottom: .8rem; }
    .lcb-title { font-size: 1.05rem; font-weight: 900; color: #111827; margin: 0; }
    .lcb-sub { font-size: .75rem; color: #6b7280; margin: .1rem 0 0; }
    .lcb-close { border: 0; background: transparent; border-radius: .6rem; width: 2rem; height: 2rem; cursor: pointer; color: #6b7280; font-size: 1.3rem; line-height: 1; }
    .lcb-close:hover { background: #f3f4f6; }
    .lcb-view { overflow: hidden; border-radius: .9rem; background: #0f172a; min-height: 160px; }
    .lcb-view video { width: 100% !important; display: block; }
    .lcb-status { margin: .7rem 0 0; font-size: .8rem; color: #6b7280; }
    .lcb-error { margin: .7rem 0 0; font-size: .8rem; font-weight: 600; color: #b91c1c; background: #fef2f2; border-radius: .7rem; padding: .6rem .8rem; }
    .lcb-cancel { margin-top: .8rem; width: 100%; border: 1px solid #e5e7eb; background: #fff; border-radius: .8rem; padding: .65rem; font-weight: 700; color: #374151; cursor: pointer; }
    .lcb-cancel:hover { background: #f8fafc; }
    .dark .lcb-box { background: #111827; }
    .dark .lcb-title { color: #f9fafb; }
    .dark .lcb-cancel { background: #1f2937; border-color: #374151; color: #e5e7eb; }
</style>
<script>
(function () {
    if (window.leerCodigoBarras) return;

    function cargarLibreria() {
        if (window.Html5Qrcode) return Promise.resolve();
        if (window._html5qrLoading) return window._html5qrLoading;
        window._html5qrLoading = new Promise(function (resolve, reject) {
            var s = document.createElement('script');
            s.src = 'https://cdn.jsdelivr.net/npm/html5-qrcode@2.3.8/html5-qrcode.min.js';
            s.onload = function () { resolve(); };
            s.onerror = function () { window._html5qrLoading = null; reject(new Error('No se pudo cargar el lector. Verificá tu conexión a internet.')); };
            document.head.appendChild(s);
        });
        return window._html5qrLoading;
    }

    function pitido() {
        try {
            var ctx = new (window.AudioContext || window.webkitAudioContext)();
            var osc = ctx.createOscillator();
            osc.frequency.value = 880;
            osc.connect(ctx.destination);
            osc.start();
            setTimeout(function () { osc.stop(); ctx.close(); }, 120);
        } catch (e) {}
        if (navigator.vibrate) navigator.vibrate(60);
    }

    window.leerCodigoBarras = function () {
        return new Promise(function (resolve) {
            var back = document.createElement('div');
            back.className = 'lcb-back';
            back.innerHTML =
                '<div class="lcb-box" role="dialog" aria-modal="true" aria-label="Leer código de barras">' +
                    '<div class="lcb-head"><div><p class="lcb-title">Leer código de barras</p>' +
                    '<p class="lcb-sub">Apuntá la cámara al código del producto</p></div>' +
                    '<button type="button" class="lcb-close" aria-label="Cerrar">&times;</button></div>' +
                    '<div class="lcb-view"><div id="lcb-reader"></div></div>' +
                    '<p class="lcb-status">Iniciando cámara...</p>' +
                    '<p class="lcb-error" style="display:none"></p>' +
                    '<button type="button" class="lcb-cancel">Cancelar</button>' +
                '</div>';
            document.body.appendChild(back);

            var estado = back.querySelector('.lcb-status');
            var error = back.querySelector('.lcb-error');
            var lector = null;
            var terminado = false;

            function mostrarError(msg) {
                estado.style.display = 'none';
                error.textContent = msg;
                error.style.display = '';
            }

            function cerrar(codigo) {
                if (terminado) return;
                terminado = true;
                document.removeEventListener('keydown', alEscape, true);
                var sc = lector;
                lector = null;
                var fin = function () { back.remove(); resolve(codigo); };
                if (!sc) return fin();
                Promise.resolve().then(function () { return sc.stop(); }).catch(function () {})
                    .then(function () { try { sc.clear(); } catch (e) {} fin(); });
            }

            // Escape cierra el lector sin cerrar también la ventana del formulario que está debajo
            function alEscape(e) {
                if (e.key === 'Escape') { e.stopPropagation(); e.preventDefault(); cerrar(null); }
            }
            document.addEventListener('keydown', alEscape, true);
            back.querySelector('.lcb-close').onclick = function () { cerrar(null); };
            back.querySelector('.lcb-cancel').onclick = function () { cerrar(null); };
            back.addEventListener('click', function (e) { if (e.target === back) cerrar(null); });

            if (!window.isSecureContext || !(navigator.mediaDevices && navigator.mediaDevices.getUserMedia)) {
                mostrarError('La cámara solo funciona en una conexión segura (https) y con un navegador compatible.');
                return;
            }

            cargarLibreria().then(function () {
                if (terminado) return;
                var F = window.Html5QrcodeSupportedFormats;

                // La librería decodifica a la resolución con que se DIBUJA el video: se trabaja en un lienzo grande
                // y se muestra reducido (igual que en Ventas), si no el código queda aplastado y no se lee.
                var host = back.querySelector('#lcb-reader');
                var wrap = host.parentElement;
                var LIENZO = 1280;
                host.style.width = LIENZO + 'px';
                host.style.transformOrigin = 'top left';
                var ajustar = function () {
                    var s = wrap.clientWidth / LIENZO;
                    host.style.transform = 'scale(' + s + ')';
                    wrap.style.height = Math.max(160, Math.round(host.offsetHeight * s)) + 'px';
                };
                ajustar();

                lector = new Html5Qrcode('lcb-reader', {
                    formatsToSupport: [F.EAN_13, F.EAN_8, F.UPC_A, F.UPC_E, F.CODE_128, F.CODE_39, F.CODE_93, F.ITF, F.QR_CODE],
                    experimentalFeatures: { useBarCodeDetectorIfSupported: true },
                    verbose: false,
                });

                return lector.start(
                    { facingMode: 'environment' },
                    {
                        fps: 15,
                        disableFlip: true,
                        qrbox: function (w, h) { return { width: Math.floor(w * 0.92), height: Math.floor(Math.min(h * 0.7, w * 0.55)) }; },
                        videoConstraints: { facingMode: { ideal: 'environment' }, width: { ideal: 1920 }, height: { ideal: 1080 } },
                    },
                    function (texto) {
                        if (!texto || terminado) return;
                        pitido();
                        cerrar(String(texto).trim());
                    },
                    function () {}
                ).then(function () {
                    if (terminado) return;
                    try { lector.applyVideoConstraints({ focusMode: 'continuous' }).catch(function () {}); } catch (e) {}
                    [150, 500, 1200].forEach(function (ms) { setTimeout(ajustar, ms); });
                    estado.textContent = 'Acercá el código, con buena luz, y mantenelo quieto.';
                });
            }).catch(function (e) {
                var msg = String((e && e.message) || e);
                mostrarError(/Permission|NotAllowed|denied/i.test(msg)
                    ? 'No se permitió el acceso a la cámara. Habilitá el permiso en el navegador e intentá de nuevo.'
                    : /NotFound|no camera|Requested device not found/i.test(msg)
                        ? 'No se encontró ninguna cámara en este dispositivo.'
                        : (msg || 'No se pudo iniciar la cámara.'));
                var sc = lector;
                lector = null;
                if (sc) { try { sc.stop().catch(function () {}); } catch (x) {} }
            });
        });
    };

    /** Botón de un campo de texto de Filament: lee el código y lo escribe en el campo (como si se tipeara). */
    window.leerCodigoEnCampo = function (boton) {
        var campo = boton.closest('.fi-input-wrp');
        var input = campo && campo.querySelector('input');
        if (!input) return;
        window.leerCodigoBarras().then(function (codigo) {
            if (!codigo) return;
            input.value = codigo.slice(0, input.maxLength > 0 ? input.maxLength : 999);
            input.dispatchEvent(new Event('input', { bubbles: true }));
            input.dispatchEvent(new Event('change', { bubbles: true }));
            input.focus();
        });
    };
})();
</script>
