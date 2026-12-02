import './bootstrap';

document.querySelectorAll('form[data-confirmar]').forEach((form) => {
    form.addEventListener('submit', (event) => {
        if (!window.confirm(form.dataset.confirmar)) {
            event.preventDefault();
        }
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
document.querySelectorAll('[data-abrir-modal]').forEach((boton) => {
    boton.addEventListener('click', () => document.getElementById(boton.dataset.abrirModal)?.showModal());
});
document.querySelectorAll('dialog [data-cerrar-modal]').forEach((boton) => {
    boton.addEventListener('click', () => boton.closest('dialog')?.close());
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
