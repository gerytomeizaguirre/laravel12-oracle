import './bootstrap';

// Fase 2: confirmaciones en un diálogo accesible (foco, Escape y botón Cancelar) en lugar de window.confirm.
// Sin JavaScript el formulario se envía igual y el servidor aplica sus validaciones y permisos.
let dialogoConfirmacion;
const confirmar = (mensaje, peligro) => new Promise((resolver) => {
    if (!dialogoConfirmacion) {
        dialogoConfirmacion = document.createElement('dialog');
        dialogoConfirmacion.setAttribute('aria-labelledby', 'confirmacion-titulo');
        dialogoConfirmacion.setAttribute('aria-describedby', 'confirmacion-mensaje');
        dialogoConfirmacion.className = 'w-[calc(100vw-2rem)] max-w-md rounded-2xl border border-slate-200 p-0 shadow-xl backdrop:bg-slate-900/50';
        dialogoConfirmacion.innerHTML = '<div class="p-6"><h2 id="confirmacion-titulo" class="text-lg font-semibold">Confirmar acción</h2>'
            + '<p id="confirmacion-mensaje" class="mt-2 text-sm leading-6 text-slate-700"></p></div>'
            + '<div class="flex flex-col-reverse gap-2 border-t border-slate-100 bg-slate-50 px-6 py-4 sm:flex-row sm:justify-end">'
            + '<button type="button" value="no" class="boton-secundario">Cancelar</button>'
            + '<button type="button" value="si" class="boton">Confirmar</button></div>';
        document.body.append(dialogoConfirmacion);
    }
    const d = dialogoConfirmacion;
    d.querySelector('#confirmacion-mensaje').textContent = mensaje;
    const aceptar = d.querySelector('button[value="si"]');
    aceptar.className = peligro ? 'boton-peligro' : 'boton';
    const cerrar = (valor) => { d.close(); resolver(valor); };
    d.querySelector('button[value="no"]').onclick = () => cerrar(false);
    aceptar.onclick = () => cerrar(true);
    d.oncancel = (e) => { e.preventDefault(); cerrar(false); };
    d.showModal();
    d.querySelector('button[value="no"]').focus();
});
document.querySelectorAll('form[data-confirmar]').forEach((form) => {
    form.addEventListener('submit', (event) => {
        if (form.dataset.confirmado) {
            delete form.dataset.confirmado;
            return;
        }
        event.preventDefault();
        event.stopImmediatePropagation();
        const boton = event.submitter;
        const peligro = /eliminar|revocar|desactivar|anular|cancelar|rechazar|retirar|borrar/i.test(form.dataset.confirmar);
        confirmar(form.dataset.confirmar, peligro).then((ok) => {
            if (!ok) { boton?.focus(); return; }
            form.dataset.confirmado = '1';
            form.requestSubmit(boton && boton.form === form ? boton : undefined);
        });
    });
});

// Formulario de operaciones: muestra solo los supervisores asignados al área elegida y, si la orden tiene
// proceso (M5.2), con acceso vigente a ese proceso. Área y proceso fijos llegan como data-*. Es una ayuda
// visual; el servidor vuelve a validar ambas relaciones.
document.querySelectorAll('select[data-supervisor-orden]').forEach((supervisor) => {
    const area = document.getElementById('area_id');
    const proceso = document.getElementById('proceso_id');
    const aviso = document.getElementById(`${supervisor.id}-sin-opciones`);
    const aplicar = () => {
        const areaId = area ? area.value : (supervisor.dataset.areaFija || '');
        const procesoId = proceso ? proceso.value : (supervisor.dataset.procesoFijo || '');
        let visibles = 0;
        Array.from(supervisor.options).forEach((opcion) => {
            if (!opcion.value) return;
            const coincide = areaId !== '' && (opcion.dataset.areas || '').split(',').includes(areaId)
                && (procesoId === '' || (opcion.dataset.procesos || '').split(',').includes(procesoId));
            opcion.hidden = !coincide;
            opcion.disabled = !coincide;
            if (coincide) visibles += 1;
        });
        if (supervisor.selectedOptions[0]?.disabled) supervisor.value = '';
        if (aviso) aviso.hidden = areaId === '' || visibles > 0;
    };
    area?.addEventListener('change', aplicar);
    proceso?.addEventListener('change', aplicar);
    aplicar();
});

// Formulario de actividades: muestra solo los operadores del área de la operación elegida y, si la orden
// tiene proceso (M5.2), asignados a ese proceso. Es una ayuda visual; el servidor vuelve a validar el
// responsable con la operación bloqueada.
document.querySelectorAll('select[data-filtra-responsables]').forEach((operacion) => {
    const responsable = document.getElementById(operacion.dataset.filtraResponsables);
    const aviso = document.getElementById(`${operacion.dataset.filtraResponsables}-sin-opciones`);
    const aplicar = () => {
        const area = operacion.selectedOptions[0]?.dataset.area || '';
        const proceso = operacion.selectedOptions[0]?.dataset.proceso || '';
        let visibles = 0;
        Array.from(responsable.options).forEach((opcion) => {
            if (!opcion.value) return;
            const coincide = area !== '' && opcion.dataset.areas === area
                && (proceso === '' || (opcion.dataset.procesos || '').split(',').includes(proceso));
            opcion.hidden = !coincide;
            opcion.disabled = !coincide;
            if (coincide) visibles += 1;
        });
        if (responsable.selectedOptions[0]?.disabled) responsable.value = '';
        if (aviso) aviso.hidden = area === '' || visibles > 0;
    };
    operacion.addEventListener('change', aplicar);
    aplicar();
});

// Formulario de recursos: la cantidad y la unidad solo aplican a recursos por cantidad.
// El servidor ignora esos campos para recursos individuales.
// M9.1: el activo M3 solo se vincula a recursos individuales; al pasar a «por cantidad» se quita.
const tiposRecurso = document.querySelectorAll('input[data-tipo-recurso]');
const soloCantidad = document.querySelector('[data-solo-cantidad]');
const soloIndividual = document.querySelector('[data-solo-individual]');
if (tiposRecurso.length && soloCantidad) {
    const aplicar = () => {
        const marcado = Array.from(tiposRecurso).find((radio) => radio.checked);
        soloCantidad.hidden = marcado?.value !== 'cantidad';
        if (soloIndividual) {
            soloIndividual.hidden = marcado?.value === 'cantidad';
            const activo = soloIndividual.querySelector('select');
            if (soloIndividual.hidden && activo) activo.value = '';
        }
    };
    tiposRecurso.forEach((radio) => radio.addEventListener('change', aplicar));
    aplicar();
}

// M9.1: procesos del área custodio elegida. Cambiar el área reinicia el proceso (y con él subárea y activo,
// mediante el filtro de contexto). Ayuda visual: ValidarContextoRecurso revalida en el servidor.
document.querySelectorAll('[data-contexto-recurso]').forEach((grupo) => {
    const area = grupo.querySelector('select[name="area_id"]');
    const proceso = grupo.querySelector('select[name="proceso_id"]');
    const filtrar = () => {
        Array.from(proceso.options).forEach((opcion) => {
            if (!opcion.value) return;
            const visible = area.value !== '' && opcion.dataset.area === area.value;
            opcion.hidden = !visible;
            opcion.disabled = !visible;
        });
    };
    area.addEventListener('change', () => {
        proceso.value = '';
        filtrar();
        proceso.dispatchEvent(new Event('change'));
    });
    filtrar();
});

// Nueva reserva: muestra solo las actividades de la operación elegida.
// Es una ayuda visual; el servidor vuelve a validar el vínculo con las filas bloqueadas.
document.querySelectorAll('select[data-filtra-actividades]').forEach((operacion) => {
    const actividad = document.getElementById(operacion.dataset.filtraActividades);
    const aplicar = () => {
        Array.from(actividad.options).forEach((opcion) => {
            if (!opcion.value) return;
            const coincide = operacion.value !== '' && opcion.dataset.operacion === operacion.value;
            opcion.hidden = !coincide;
            opcion.disabled = !coincide;
        });
        if (actividad.selectedOptions[0]?.disabled) actividad.value = '';
    };
    operacion.addEventListener('change', aplicar);
    aplicar();
});

// Activos: subáreas del proceso elegido (formulario y filtros) y tipos habilitados en ese proceso.
// Es una ayuda visual; GuardarActivo vuelve a validar proceso, subárea y tipo con filas bloqueadas.
document.querySelectorAll('select[data-filtra-subareas]').forEach((proceso) => {
    const subarea = document.getElementById(proceso.dataset.filtraSubareas);
    const aplicar = () => {
        Array.from(subarea.options).forEach((opcion) => {
            if (!opcion.value) return;
            const coincide = proceso.value === '' ? !proceso.required : opcion.dataset.proceso === proceso.value;
            opcion.hidden = !coincide;
            opcion.disabled = !coincide;
        });
        if (subarea.selectedOptions[0]?.disabled) subarea.value = '';
    };
    proceso.addEventListener('change', aplicar);
    aplicar();
});

document.querySelectorAll('select[data-filtra-tipos]').forEach((proceso) => {
    const tipo = document.getElementById(proceso.dataset.filtraTipos);
    const aviso = document.getElementById(`${proceso.dataset.filtraTipos}-sin-opciones`);
    const aplicar = () => {
        let visibles = 0;
        Array.from(tipo.options).forEach((opcion) => {
            if (!opcion.value) return;
            const habilitado = (opcion.dataset.procesos || '').split(',').includes(proceso.value);
            const conservado = opcion.dataset.conservaEn !== undefined && opcion.dataset.conservaEn === proceso.value;
            const coincide = proceso.value !== '' && (habilitado || conservado);
            opcion.hidden = !coincide;
            opcion.disabled = !coincide;
            if (coincide) visibles += 1;
        });
        if (tipo.selectedOptions[0]?.disabled) tipo.value = '';
        // Sin proceso elegido la lista está vacía: también entonces se explica qué hacer (antes quedaba vacía sin aviso).
        if (aviso) aviso.hidden = visibles > 0;
    };
    proceso.addEventListener('change', aplicar);
    aplicar();
});

// Infraestructura primero: su área acota los procesos técnicos y su subárea determina el proceso cuando existe.
// La Action valida de nuevo estas relaciones en el servidor.
document.querySelectorAll('select[name="infraestructura_id"]').forEach((infraestructura) => {
    const proceso = document.getElementById('proceso_id');
    const subarea = document.getElementById('subarea_id');
    if (!proceso || !subarea) return;

    const aplicar = () => {
        if (!infraestructura.value) return;
        const seleccion = infraestructura.selectedOptions[0];
        const areaId = seleccion?.dataset.area || '';
        const subareaId = seleccion?.dataset.subarea || '';
        const permitidos = Array.from(proceso.options).filter((opcion) => opcion.value && opcion.dataset.area === areaId);
        Array.from(proceso.options).forEach((opcion) => {
            if (!opcion.value) return;
            opcion.hidden = opcion.dataset.area !== areaId;
            opcion.disabled = opcion.hidden;
        });
        const procesoDeSubarea = subareaId ? Array.from(subarea.options).find((opcion) => opcion.value === subareaId)?.dataset.proceso : null;
        const elegido = procesoDeSubarea || (permitidos.length === 1 ? permitidos[0].value : '');
        if (elegido && (!proceso.value || proceso.selectedOptions[0]?.disabled || procesoDeSubarea)) {
            proceso.value = elegido;
        } else if (proceso.selectedOptions[0]?.disabled) {
            proceso.value = '';
        }
        proceso.dispatchEvent(new Event('change'));
        if (subareaId && !subarea.querySelector(`option[value="${subareaId}"]`)?.disabled) subarea.value = subareaId;
    };
    infraestructura.addEventListener('change', aplicar);
    aplicar();
});
// Catálogo M4: activos del proceso elegido y, si se indican, de la subárea y el tipo elegidos.
// Se registra después de los filtros de subárea y tipo para leer sus valores ya reiniciados.
document.querySelectorAll('select[data-filtra-activos]').forEach((proceso) => {
    const activo = document.getElementById(proceso.dataset.filtraActivos);
    const subarea = activo.dataset.subarea ? document.getElementById(activo.dataset.subarea) : null;
    const tipo = activo.dataset.tipo ? document.getElementById(activo.dataset.tipo) : null;
    const aplicar = () => {
        Array.from(activo.options).forEach((opcion) => {
            if (!opcion.value) return;
            const coincide = proceso.value !== '' && opcion.dataset.proceso === proceso.value
                && (!subarea || subarea.value === '' || opcion.dataset.subarea === subarea.value)
                && (!tipo || tipo.value === '' || opcion.dataset.tipo === tipo.value);
            opcion.hidden = !coincide;
            opcion.disabled = !coincide;
        });
        if (activo.selectedOptions[0]?.disabled) activo.value = '';
    };
    [proceso, subarea, tipo].filter(Boolean).forEach((campo) => campo.addEventListener('change', aplicar));
    aplicar();
});

// Regla de aplicabilidad: solo se muestra y envía el destino del nivel elegido (los ocultos se desactivan).
document.querySelectorAll('form[data-aplicacion]').forEach((form) => {
    const aplicar = () => {
        const nivel = form.querySelector('input[name="nivel"]:checked')?.value;
        form.querySelectorAll('[data-nivel-campo]').forEach((bloque) => {
            const visible = bloque.dataset.nivelCampo === nivel;
            bloque.hidden = !visible;
            bloque.querySelectorAll('select').forEach((campo) => { campo.disabled = !visible; });
        });
    };
    form.querySelectorAll('input[name="nivel"]').forEach((radio) => radio.addEventListener('change', aplicar));
    aplicar();
});

// Sueldos: por día se muestra una sola fecha; por semana o mes, el rango desde–hasta (los campos ocultos no se envían).
document.querySelectorAll('form[data-periodo-sueldos]').forEach((form) => {
    const aplicar = () => {
        const tipo = form.querySelector('input[name="agrupacion"]:checked')?.value === 'dia' ? 'dia' : 'rango';
        form.querySelectorAll('[data-campo-periodo]').forEach((bloque) => {
            const visible = bloque.dataset.campoPeriodo === tipo;
            bloque.hidden = !visible;
            bloque.querySelectorAll('input').forEach((campo) => { campo.disabled = !visible; });
        });
    };
    form.querySelectorAll('input[name="agrupacion"]').forEach((radio) => radio.addEventListener('change', aplicar));
    aplicar();
});

// Plantilla: secciones de periodicidad según el tipo, detalle de evidencia y filas de criterios.
// El servidor anula los campos que no corresponden al tipo elegido.
document.querySelectorAll('[data-periodicidad]').forEach((grupo) => {
    const secciones = { tiempo: ['tiempo', 'tiempo_y_uso'], uso: ['uso', 'tiempo_y_uso'], combinacion: ['tiempo_y_uso'] };
    const aplicar = () => {
        const tipo = grupo.querySelector('input[name="periodicidad"]:checked')?.value;
        grupo.querySelectorAll('[data-seccion]').forEach((seccion) => {
            seccion.hidden = !secciones[seccion.dataset.seccion].includes(tipo);
        });
    };
    grupo.querySelectorAll('input[name="periodicidad"]').forEach((radio) => radio.addEventListener('change', aplicar));
    aplicar();
});

document.querySelectorAll('input[data-evidencia]').forEach((casilla) => {
    const detalle = casilla.form.querySelector('[data-detalle-evidencia]');
    const aplicar = () => { detalle.hidden = !casilla.checked; };
    casilla.addEventListener('change', aplicar);
    aplicar();
});

document.querySelectorAll('[data-agregar-criterio]').forEach((boton) => {
    const lista = boton.parentElement.querySelector('[data-criterios]');
    const plantilla = boton.parentElement.querySelector('template[data-plantilla-criterio]');
    boton.addEventListener('click', () => {
        const indice = Number(lista.dataset.siguiente);
        lista.dataset.siguiente = String(indice + 1);
        lista.insertAdjacentHTML('beforeend', plantilla.innerHTML.replaceAll('__INDICE__', String(indice)));
        lista.lastElementChild?.querySelector('input[type="text"]')?.focus();
    });
});

// Órdenes M5.2: subáreas del proceso elegido y activos del proceso y la subárea. Cambiar el proceso reinicia
// subárea y activo; elegir un activo con subárea la fija. Ayuda visual: ResolverContextoOperacion revalida todo.
document.querySelectorAll('[data-contexto-orden]').forEach((grupo) => {
    const proceso = grupo.querySelector('select[name="proceso_id"]');
    const subarea = grupo.querySelector('select[name="subarea_id"]');
    const activo = grupo.querySelector('select[name="activo_id"]');
    const mostrar = (opcion, visible) => {
        opcion.hidden = !visible;
        opcion.disabled = !visible;
    };
    const filtrar = () => {
        Array.from(subarea.options).forEach((opcion) => {
            if (opcion.value) mostrar(opcion, proceso.value !== '' && opcion.dataset.proceso === proceso.value);
        });
        if (subarea.selectedOptions[0]?.disabled) subarea.value = '';
        Array.from(activo.options).forEach((opcion) => {
            if (opcion.value) {
                mostrar(opcion, proceso.value !== '' && opcion.dataset.proceso === proceso.value
                    && (subarea.value === '' || opcion.dataset.subarea === subarea.value));
            }
        });
        if (activo.selectedOptions[0]?.disabled) activo.value = '';
    };
    proceso.addEventListener('change', () => {
        subarea.value = '';
        activo.value = '';
        filtrar();
    });
    subarea.addEventListener('change', filtrar);
    activo.addEventListener('change', () => {
        const propia = activo.selectedOptions[0]?.dataset.subarea;
        if (propia) subarea.value = propia;
        filtrar();
    });
    filtrar();
});

// Altas de órdenes y actividades: ignora un segundo envío mientras el primero está en curso. El servidor
// también descarta reenvíos con el identificador del formulario (token_envio).
document.querySelectorAll('form[data-envio-unico]').forEach((form) => {
    form.addEventListener('submit', (event) => {
        if (form.dataset.enviando) {
            event.preventDefault();
            return;
        }
        form.dataset.enviando = '1';
        form.setAttribute('aria-busy', 'true');
    });
    window.addEventListener('pageshow', () => {
        delete form.dataset.enviando;
        form.removeAttribute('aria-busy');
    });
});

// Despacho F1.4: indica la consulta en curso y evita envíos dobles; escribir una descripción la selecciona.
document.querySelectorAll('form[data-despacho]').forEach((form) => {
    const boton = form.querySelector('button[type="submit"][data-texto-carga]');
    const texto = boton?.textContent;
    form.addEventListener('submit', () => {
        form.setAttribute('aria-busy', 'true');
        if (boton) {
            boton.disabled = true;
            boton.textContent = boton.dataset.textoCarga;
        }
    });
    window.addEventListener('pageshow', () => {
        form.removeAttribute('aria-busy');
        if (boton) {
            boton.disabled = false;
            boton.textContent = texto;
        }
    });
    const descripcion = form.querySelector('textarea[name="descripcion"]');
    const opcion = form.querySelector('input[data-despacho-descripcion]');
    if (descripcion && opcion) {
        descripcion.addEventListener('input', () => { opcion.checked = true; });
    }
});

document.querySelectorAll('[data-password-toggle]').forEach((button) => {
    const originalLabel = button.getAttribute('aria-label');
    button.addEventListener('click', () => {
        const input = document.getElementById(button.dataset.passwordToggle);
        const visible = input.type === 'password';
        input.type = visible ? 'text' : 'password';
        button.textContent = visible ? 'Ocultar' : 'Mostrar';
        button.setAttribute('aria-pressed', String(visible));
        button.setAttribute('aria-label', visible ? originalLabel.replace('Mostrar', 'Ocultar') : originalLabel);
    });
});

// M6.1: plantillas y responsables del proceso elegido (opciones con data-procesos="1,2"; data-conserva-en mantiene
// la referencia que el plan ya tenía). Es una ayuda: GuardarPlanMantenimiento vuelve a validarlo todo en el servidor.
document.querySelectorAll('select[data-filtra-por-proceso]').forEach((proceso) => {
    const destinos = proceso.dataset.filtraPorProceso.split(' ').map((id) => document.getElementById(id)).filter(Boolean);
    const aplicar = () => {
        destinos.forEach((destino) => {
            Array.from(destino.options).forEach((opcion) => {
                if (!opcion.value) return;
                const coincide = proceso.value !== '' && ((opcion.dataset.procesos || '').split(',').includes(proceso.value)
                    || opcion.dataset.conservaEn === proceso.value);
                opcion.hidden = !coincide;
                opcion.disabled = !coincide;
            });
            if (destino.selectedOptions[0]?.disabled) destino.value = '';
        });
    };
    proceso.addEventListener('change', aplicar);
    aplicar();
});

// Modales de acciones cortas (crear tarea, asignar responsable, cambiar estado, confirmar eliminación): <dialog>
// nativo, sin iframes. El formulario interior se envía de forma normal; con errores de validación el servidor marca
// el diálogo con data-abrir-al-cargar para reabrirlo con los mensajes.
// Fase 2: el foco vuelve al botón que abrió el diálogo y, si el usuario escribió algo, se pide confirmación antes de
// cerrarlo para no perder lo escrito por accidente.
const modificado = (dialogo) => Array.from(dialogo.querySelectorAll('input, select, textarea')).some((c) => {
    if (c.type === 'hidden' || c.type === 'submit') return false;
    if (c.type === 'checkbox' || c.type === 'radio') return c.checked !== c.defaultChecked;
    if (c.tagName === 'SELECT') return Array.from(c.options).some((o) => o.selected !== o.defaultSelected);
    return c.value !== c.defaultValue;
});
const cerrarModal = (dialogo) => {
    if (modificado(dialogo) && !window.confirm('Hay datos escritos sin guardar. ¿Cerrar de todos modos?')) return;
    dialogo.close();
};
document.querySelectorAll('[data-abrir-modal]').forEach((boton) => {
    boton.addEventListener('click', () => {
        const dialogo = document.getElementById(boton.dataset.abrirModal);
        if (!dialogo) return;
        dialogo.addEventListener('close', () => boton.focus(), { once: true });
        dialogo.showModal();
    });
});
document.querySelectorAll('dialog [data-cerrar-modal]').forEach((boton) => {
    boton.addEventListener('click', () => cerrarModal(boton.closest('dialog')));
});
document.querySelectorAll('dialog:has([data-cerrar-modal])').forEach((dialogo) => {
    dialogo.addEventListener('cancel', (e) => { e.preventDefault(); cerrarModal(dialogo); });
    // Clic en el fondo oscuro: cierra igual que el botón.
    dialogo.addEventListener('click', (e) => { if (e.target === dialogo) cerrarModal(dialogo); });
});
document.querySelectorAll('dialog[data-abrir-al-cargar]').forEach((dialogo) => dialogo.showModal());

// Infraestructura crítica: muestra solo las subáreas del área elegida (ayuda visual; el servidor revalida).
document.querySelectorAll('select[data-filtra-subareas-area]').forEach((area) => {
    const subarea = document.getElementById(area.dataset.filtraSubareasArea);
    if (!subarea) return;
    const aplicar = () => {
        Array.from(subarea.options).forEach((opcion) => {
            if (!opcion.value) return;
            const visible = opcion.dataset.area === area.value;
            opcion.hidden = !visible;
            if (!visible && opcion.selected) subarea.value = '';
        });
    };
    area.addEventListener('change', aplicar);
    aplicar();
});

// Fase 2 — Menú lateral en celular y tableta: panel deslizable con fondo, Escape y retorno del foco.
(() => {
    const menu = document.querySelector('[data-menu-lateral]');
    const abrir = document.querySelector('[data-menu-abrir]');
    const fondo = document.querySelector('[data-menu-fondo]');
    if (!menu || !abrir) return;
    const escritorio = window.matchMedia('(min-width: 1024px)');
    const cerrar = (devolverFoco = true) => {
        delete menu.dataset.abierto;
        fondo?.setAttribute('hidden', '');
        abrir.setAttribute('aria-expanded', 'false');
        document.body.classList.remove('overflow-hidden');
        if (devolverFoco) abrir.focus();
    };
    // data-abierto vale '' (falso en JS) cuando el menú está abierto: se comprueba su existencia, no su valor.
    const actualizarInert = () => { menu.inert = !escritorio.matches && menu.dataset.abierto === undefined; };
    abrir.addEventListener('click', () => {
        menu.dataset.abierto = '';
        fondo?.removeAttribute('hidden');
        abrir.setAttribute('aria-expanded', 'true');
        document.body.classList.add('overflow-hidden');
        actualizarInert();
        (menu.querySelector('[aria-current="page"]') || menu.querySelector('a'))?.focus();
    });
    menu.querySelector('[data-menu-cerrar]')?.addEventListener('click', () => { cerrar(); actualizarInert(); });
    fondo?.addEventListener('click', () => { cerrar(); actualizarInert(); });
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && menu.dataset.abierto !== undefined) { cerrar(); actualizarInert(); }
    });
    escritorio.addEventListener('change', () => { cerrar(false); actualizarInert(); });
    actualizarInert();
})();

// Desplegables del encabezado (campana y perfil): uno abierto a la vez; se cierran con Escape, clic fuera o «Cerrar».
document.querySelectorAll('details[data-desplegable]').forEach((det) => {
    det.addEventListener('toggle', () => {
        if (!det.open) return;
        document.querySelectorAll('details[data-desplegable][open]').forEach((otro) => { if (otro !== det) otro.open = false; });
    });
    det.querySelector('[data-cerrar-desplegable]')?.addEventListener('click', () => {
        det.open = false;
        det.querySelector('summary')?.focus();
    });
});
document.addEventListener('click', (e) => {
    document.querySelectorAll('details[data-desplegable][open]').forEach((det) => { if (!det.contains(e.target)) det.open = false; });
});
document.addEventListener('keydown', (e) => {
    if (e.key !== 'Escape') return;
    document.querySelectorAll('details[data-desplegable][open]').forEach((det) => {
        det.open = false;
        det.querySelector('summary')?.focus();
    });
});

// Campos obligatorios: asterisco visible junto a la etiqueta (el atributo required ya lo anuncia al lector).
document.querySelectorAll('main input[required], main select[required], main textarea[required]').forEach((campo) => {
    if (!campo.id || campo.type === 'hidden' || campo.type === 'radio' || campo.type === 'checkbox') return;
    const etiqueta = document.querySelector(`label[for="${CSS.escape(campo.id)}"]`);
    if (!etiqueta || etiqueta.querySelector('.obligatorio')) return;
    const marca = document.createElement('span');
    marca.className = 'obligatorio';
    marca.setAttribute('aria-hidden', 'true');
    marca.textContent = '*';
    etiqueta.append(marca);
});

// Indicador de envío: el botón pulsado muestra un girador y el formulario ignora un segundo envío. No se deshabilitan
// los controles (un botón deshabilitado no envía su name/value) ni se borra lo escrito; al volver atrás se restablece.
const zonaAvisos = (() => {
    const z = document.createElement('div');
    z.setAttribute('role', 'status');
    z.setAttribute('aria-live', 'polite');
    z.className = 'pointer-events-none fixed inset-x-3 bottom-4 z-[70] flex justify-center sm:inset-x-auto sm:right-6';
    document.body.append(z);
    return z;
})();
const avisar = (texto) => {
    zonaAvisos.innerHTML = '';
    const caja = document.createElement('p');
    caja.className = 'flex items-center gap-2 rounded-xl bg-slate-900 px-4 py-3 text-sm text-white shadow-lg';
    caja.innerHTML = '<span class="girador" aria-hidden="true"></span>';
    caja.append(document.createTextNode(texto));
    zonaAvisos.append(caja);
    setTimeout(() => { if (caja.isConnected) caja.remove(); }, 6000);
};
document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || event.defaultPrevented || form.hasAttribute('data-sin-carga')) return;
    if (form.dataset.enviandose) { event.preventDefault(); return; }
    const descarga = form.target === '_blank' || form.hasAttribute('data-descarga');
    const boton = event.submitter;
    if (descarga) {
        avisar('El reporte está siendo preparado…');
        return;
    }
    form.dataset.enviandose = '1';
    form.setAttribute('aria-busy', 'true');
    if (boton) {
        boton.dataset.ocupado = '';
        boton.setAttribute('aria-disabled', 'true');
    }
    // Si la respuesta no cambia de página (p. ej., una descarga), se libera el formulario pasado un tiempo prudente.
    setTimeout(() => {
        delete form.dataset.enviandose;
        form.removeAttribute('aria-busy');
        if (boton) { delete boton.dataset.ocupado; boton.removeAttribute('aria-disabled'); }
    }, 20000);
    // Las cargas de archivos pueden tardar: se informa sin bloquear la pantalla.
    if (form.querySelector('input[type="file"]')?.files?.length) avisar('Subiendo archivo, espera un momento…');
});
window.addEventListener('pageshow', () => {
    document.querySelectorAll('form[data-enviandose]').forEach((form) => { delete form.dataset.enviandose; form.removeAttribute('aria-busy'); });
    document.querySelectorAll('[data-ocupado]').forEach((b) => { delete b.dataset.ocupado; b.removeAttribute('aria-disabled'); });
});
document.addEventListener('click', (e) => {
    const enlace = e.target.closest?.('a[href*="/exportar/"], a[data-descarga]');
    if (enlace) avisar('El reporte está siendo preparado…');
});

// Tablas anchas: se desplazan dentro de su propio contenedor (nunca la página entera). Las que ya tienen un contenedor
// desplazable se dejan igual; si la tabla no cabe, el contenedor recibe foco para desplazarla con el teclado.
document.querySelectorAll('main table').forEach((tabla) => {
    let ancestro = tabla.parentElement;
    while (ancestro && ancestro.tagName !== 'MAIN') {
        const ox = getComputedStyle(ancestro).overflowX;
        if (ox === 'auto' || ox === 'scroll') return;
        ancestro = ancestro.parentElement;
    }
    const envoltura = document.createElement('div');
    envoltura.className = 'tabla-contenedor';
    tabla.replaceWith(envoltura);
    envoltura.append(tabla);
    if (envoltura.scrollWidth > envoltura.clientWidth + 1) {
        envoltura.tabIndex = 0;
        envoltura.setAttribute('role', 'region');
        envoltura.setAttribute('aria-label', (tabla.caption?.textContent || 'Tabla') + ' (desplázala hacia los lados para ver todas las columnas)');
    }
});

// Fase 2: secciones que dependen de la modalidad del proyecto (p. ej., la justificación de la ejecución mixta). El
// servidor decide el estado inicial y vuelve a validar; aquí solo se muestra u oculta al cambiar la opción.
document.querySelectorAll('input[type="radio"][name="modalidad"]').forEach((opcion) => {
    opcion.addEventListener('change', () => {
        const formulario = opcion.form;
        if (!formulario) return;
        formulario.querySelectorAll('[data-solo-modalidad]').forEach((seccion) => {
            seccion.hidden = seccion.dataset.soloModalidad !== opcion.value;
        });
    });
});

// Fase 2 (Activos): el área y la criticidad se derivan de la infraestructura elegida (solo informativo; el servidor valida).
document.addEventListener('change', (evento) => {
    const select = evento.target;
    if (!(select instanceof HTMLSelectElement) || select.id !== 'infraestructura_id') return;
    const opcion = select.selectedOptions[0];
    const contexto = select.closest('form')?.querySelector('[data-contexto-infraestructura]');
    if (!contexto || !opcion) return;
    contexto.querySelector('[data-infra-area]').textContent = opcion.dataset.areaNombre || 'según la infraestructura';
    contexto.querySelector('[data-infra-criticidad]').textContent = opcion.dataset.criticidad || 'según la infraestructura';
});

// Tareas: responsables con acceso al proceso del mantenimiento elegido (el servidor vuelve a validar ambos).
const filtrarResponsablesTarea = (formulario) => {
    const proceso = formulario.querySelector('#mantenimiento_id')?.selectedOptions[0]?.dataset.proceso;
    formulario.querySelectorAll('#responsable_id option[data-procesos]').forEach((opcion) => {
        const visible = !proceso || opcion.dataset.procesos.split(',').includes(proceso);
        opcion.hidden = !visible;
        opcion.disabled = !visible;
        if (!visible && opcion.selected) opcion.selected = false;
    });
};
document.querySelectorAll('[data-tarea-nueva]').forEach((formulario) => {
    filtrarResponsablesTarea(formulario);
    formulario.addEventListener('change', (evento) => {
        if (evento.target.matches('[data-tarea-contenedor]')) filtrarResponsablesTarea(formulario);
    });
});

// Mantenimientos: al elegir el activo, el encargado se limita a los Supervisores de su infraestructura (el servidor vuelve a validar).
const filtrarEncargados = (formulario) => {
    const infraestructura = formulario.querySelector('#activo_id')?.selectedOptions[0]?.dataset.proceso;
    formulario.querySelectorAll('#responsable_id option[data-procesos]').forEach((opcion) => {
        const visible = !infraestructura || opcion.dataset.procesos.split(',').includes(infraestructura);
        opcion.hidden = !visible;
        opcion.disabled = !visible;
        if (!visible && opcion.selected) opcion.selected = false;
    });
};
document.querySelectorAll('form').forEach((formulario) => {
    if (!formulario.querySelector('#activo_id') || !formulario.querySelector('#responsable_id option[data-procesos]')) return;
    filtrarEncargados(formulario);
    formulario.querySelector('#activo_id').addEventListener('change', () => filtrarEncargados(formulario));
});

// Plan v4: en «¿Quién la ejecuta?» solo se muestran los campos de la opción elegida (sin JS se ven todos).
document.querySelectorAll('[data-ejecucion-tarea]').forEach((grupo) => {
    const aplicar = () => {
        const elegido = grupo.querySelector('[data-ejecutor-opcion]:checked')?.value ?? 'propio';
        grupo.querySelectorAll('[data-segun-ejecutor]').forEach((bloque) => {
            bloque.hidden = bloque.dataset.segunEjecutor !== elegido;
        });
    };
    aplicar();
    grupo.addEventListener('change', (evento) => {
        if (evento.target.matches('[data-ejecutor-opcion]')) aplicar();
    });
});

// Plan v4: disparador del preventivo. Muestra los días solo con «Días específicos», el medidor solo con uso y, al elegir
// el activo, solo sus medidores (el servidor vuelve a validar todo).
document.querySelectorAll('[data-disparador-mantenimiento]').forEach((grupo) => {
    const formulario = grupo.closest('form');
    const periodicidad = formulario?.querySelector('#periodicidad');
    const activo = formulario?.querySelector('#activo_id');
    const aplicar = () => {
        const elegido = grupo.querySelector('[data-disparador-opcion]:checked')?.value ?? 'tiempo';
        grupo.querySelector('[data-segun-disparador="uso"]').hidden = elegido === 'tiempo';
        grupo.querySelector('[data-segun-disparador="calendario"]').hidden = elegido === 'uso' || periodicidad?.value !== 'dias_semana';
        if (periodicidad) periodicidad.closest('div').hidden = elegido === 'uso';
        const idActivo = activo?.value;
        grupo.querySelectorAll('[data-medidor-uso] option[data-activo]').forEach((opcion) => {
            const visible = !idActivo || opcion.dataset.activo === idActivo;
            opcion.hidden = !visible;
            opcion.disabled = !visible;
            if (!visible && opcion.selected) opcion.selected = false;
        });
    };
    aplicar();
    formulario?.addEventListener('change', aplicar);
});

// C-5: la matriz se filtra al cambiar cada selector y el activo depende de la infraestructura elegida.
document.querySelectorAll('[data-filtros-matriz]').forEach((formulario) => {
    const infra = formulario.querySelector('[data-filtro-infraestructura-matriz]');
    const activo = formulario.querySelector('[data-filtro-activo-matriz]');
    const limitar = () => {
        if (!infra || !activo) return;
        activo.querySelectorAll('option[data-infraestructura]').forEach((o) => {
            const visible = !infra.value || o.dataset.infraestructura === infra.value;
            o.hidden = !visible;
            o.disabled = !visible;
            if (!visible && o.selected) activo.value = '';
        });
    };
    limitar();
    formulario.querySelectorAll('select').forEach((s) => s.addEventListener('change', () => {
        if (s === infra) limitar();
        formulario.requestSubmit();
    }));
});
