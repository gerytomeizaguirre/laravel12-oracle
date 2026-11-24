import './bootstrap';

document.querySelectorAll('form[data-confirmar]').forEach((form) => {
    form.addEventListener('submit', (event) => {
        if (!window.confirm(form.dataset.confirmar)) {
            event.preventDefault();
        }
    });
});

// Formulario de operaciones: muestra solo los supervisores asignados al área elegida.
// Es una ayuda visual; el servidor vuelve a validar la relación área-supervisor.
document.querySelectorAll('select[data-filtra-supervisores]').forEach((area) => {
    const supervisor = document.getElementById(area.dataset.filtraSupervisores);
    const aviso = document.getElementById(`${area.dataset.filtraSupervisores}-sin-opciones`);
    const aplicar = () => {
        let visibles = 0;
        Array.from(supervisor.options).forEach((opcion) => {
            if (!opcion.value) return;
            const coincide = area.value !== '' && (opcion.dataset.areas || '').split(',').includes(area.value);
            opcion.hidden = !coincide;
            opcion.disabled = !coincide;
            if (coincide) visibles += 1;
        });
        if (supervisor.selectedOptions[0]?.disabled) supervisor.value = '';
        if (aviso) aviso.hidden = area.value === '' || visibles > 0;
    };
    area.addEventListener('change', aplicar);
    aplicar();
});

// Formulario de actividades: muestra solo los operadores del área de la operación elegida.
// Es una ayuda visual; el servidor vuelve a validar el responsable con la operación bloqueada.
document.querySelectorAll('select[data-filtra-responsables]').forEach((operacion) => {
    const responsable = document.getElementById(operacion.dataset.filtraResponsables);
    const aviso = document.getElementById(`${operacion.dataset.filtraResponsables}-sin-opciones`);
    const aplicar = () => {
        const area = operacion.selectedOptions[0]?.dataset.area || '';
        let visibles = 0;
        Array.from(responsable.options).forEach((opcion) => {
            if (!opcion.value) return;
            const coincide = area !== '' && opcion.dataset.areas === area;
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
const tiposRecurso = document.querySelectorAll('input[data-tipo-recurso]');
const soloCantidad = document.querySelector('[data-solo-cantidad]');
if (tiposRecurso.length && soloCantidad) {
    const aplicar = () => {
        const marcado = Array.from(tiposRecurso).find((radio) => radio.checked);
        soloCantidad.hidden = marcado?.value !== 'cantidad';
    };
    tiposRecurso.forEach((radio) => radio.addEventListener('change', aplicar));
    aplicar();
}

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
        if (aviso) aviso.hidden = proceso.value === '' || visibles > 0;
    };
    proceso.addEventListener('change', aplicar);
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
