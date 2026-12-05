// Equipos de campo, etapa 1: cronómetro visible y escaneo de QR en «Mi jornada». Sin dependencias externas: usa
// BarcodeDetector del navegador cuando existe; si no, queda la búsqueda manual del código (RF-108).

function formatear(segundos) {
    const h = Math.floor(segundos / 3600);
    const m = Math.floor((segundos % 3600) / 60);
    const s = segundos % 60;
    return (h > 0 ? `${h} h ` : '') + `${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`;
}

function iniciarCronometros() {
    const relojes = document.querySelectorAll('[data-cronometro]');
    if (relojes.length === 0) return;
    const actualizar = () => relojes.forEach((reloj) => {
        const inicio = Date.parse(reloj.dataset.cronometro);
        if (!Number.isNaN(inicio)) reloj.textContent = formatear(Math.max(0, Math.floor((Date.now() - inicio) / 1000)));
    });
    actualizar();
    setInterval(actualizar, 1000);
}

function iniciarEscaner() {
    const boton = document.querySelector('[data-escanear-qr]');
    const panel = document.querySelector('[data-escaner]');
    const video = panel?.querySelector('video');
    const estado = panel?.querySelector('[data-escaner-estado]');
    const formulario = document.querySelector('[data-qr-manual]');
    if (!boton || !panel || !video || !formulario) return;
    let flujo = null;

    const detener = () => {
        flujo?.getTracks().forEach((pista) => pista.stop());
        flujo = null;
        panel.hidden = true;
        boton.setAttribute('aria-expanded', 'false');
    };

    const resolver = (valor) => {
        detener();
        try {
            const url = new URL(valor, window.location.origin);
            // Solo se sigue un enlace QR de esta misma aplicación; cualquier otro texto se busca como código.
            if (url.origin === window.location.origin && /^\/q\/[A-Za-z0-9_-]{43}\/?$/.test(url.pathname)) {
                window.location.assign(url.pathname);
                return;
            }
        } catch (e) { /* no es una URL: se busca como código */ }
        formulario.querySelector('input[name="codigo"]').value = valor.slice(0, 200);
        formulario.submit();
    };

    boton.addEventListener('click', async () => {
        if (!('BarcodeDetector' in window) || !navigator.mediaDevices?.getUserMedia) {
            estado && (estado.textContent = '');
            formulario.querySelector('input[name="codigo"]').focus();
            document.querySelector('[data-qr-sin-camara]')?.removeAttribute('hidden');
            return;
        }
        try {
            const detector = new window.BarcodeDetector({ formats: ['qr_code'] });
            flujo = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' }, audio: false });
            video.srcObject = flujo;
            panel.hidden = false;
            boton.setAttribute('aria-expanded', 'true');
            await video.play();
            estado && (estado.textContent = 'Apunta la cámara al código QR del activo.');
            const buscar = async () => {
                if (!flujo) return;
                const codigos = await detector.detect(video).catch(() => []);
                if (codigos.length > 0 && codigos[0].rawValue) { resolver(codigos[0].rawValue); return; }
                requestAnimationFrame(buscar);
            };
            requestAnimationFrame(buscar);
        } catch (e) {
            detener();
            document.querySelector('[data-qr-sin-camara]')?.removeAttribute('hidden');
            formulario.querySelector('input[name="codigo"]').focus();
        }
    });
    panel.querySelector('[data-escaner-cerrar]')?.addEventListener('click', detener);
}

// Planificador del día: arrastrar una tarjeta a otra persona envía la misma reasignación que el selector de la tarjeta
// (formulario PATCH con CSRF a la ruta existente). Sin JavaScript o sin ratón, el selector sigue funcionando.
function iniciarPlanificador() {
    const formulario = document.querySelector('[data-form-reasignar]');
    if (!formulario) return;
    let url = null;
    document.querySelectorAll('[data-arrastrable]').forEach((tarjeta) => {
        tarjeta.addEventListener('dragstart', (evento) => {
            url = tarjeta.dataset.url;
            evento.dataTransfer.effectAllowed = 'move';
            evento.dataTransfer.setData('text/plain', tarjeta.dataset.titulo || '');
            tarjeta.classList.add('opacity-50');
        });
        tarjeta.addEventListener('dragend', () => tarjeta.classList.remove('opacity-50'));
    });
    document.querySelectorAll('[data-zona-persona]').forEach((zona) => {
        zona.addEventListener('dragover', (evento) => {
            if (url) {
                evento.preventDefault();
                zona.classList.add('ring-2', 'ring-marca-400');
            }
        });
        zona.addEventListener('dragleave', () => zona.classList.remove('ring-2', 'ring-marca-400'));
        zona.addEventListener('drop', (evento) => {
            evento.preventDefault();
            zona.classList.remove('ring-2', 'ring-marca-400');
            if (!url) return;
            formulario.action = url;
            formulario.querySelector('input[name="responsable_id"]').value = zona.dataset.zonaPersona;
            url = null;
            formulario.submit();
        });
    });
}

iniciarCronometros();
iniciarEscaner();
iniciarPlanificador();