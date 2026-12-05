# Permiso de trabajo

Equivalente al «Gatekeeper» de la plataforma de referencia: una lista de seguridad obligatoria antes de iniciar el
trabajo. **D-36, adoptada provisionalmente y pendiente de ratificar.** Reutiliza las inspecciones dinámicas existentes.
Migración nueva y aditiva: `2028_12_13_000001_agregar_permiso_trabajo`.

## 1. Definición

- Una **plantilla de inspección de un tipo de activo** puede marcarse como *permiso de trabajo*, desde su ficha y con
  el mismo permiso que editarla (Administrador).
  - Las plantillas genéricas, sin tipo de activo, no pueden marcarse.
  - El cambio se audita (`plantilla_inspeccion.permiso_trabajo_activado` o `…_retirado`).
- El contenido de la lista es el de la plantilla, versionada como siempre: por ejemplo, bloqueo y etiquetado (LOTO),
  ausencia de tensión o equipo de protección.

## 2. Exigencia

- Un mantenimiento, preventivo o correctivo, cuyo activo es de un tipo con permiso de trabajo activo, **no puede pasar
  a «en ejecución»** si no cumple el permiso. Tampoco se puede **registrar tiempo** en él desde «Mi jornada».
- **Se cumple** con una inspección de esa plantilla vinculada al mantenimiento cuyo resultado más reciente es
  **conforme**.
  - Si es **no conforme**, sigue bloqueado: se corrige lo observado y se registra otra.
  - Un permiso de otro mantenimiento no sirve.
- La ficha del mantenimiento muestra la sección «Permiso de trabajo», con el estado pendiente, no conforme o conforme,
  y el botón para registrarlo, que abre el formulario de inspección ya vinculado.

## 3. Vínculo y seguridad

- Registra el permiso quien puede ejecutar el mantenimiento, sobre el mismo activo y con el mantenimiento abierto. Se
  revalida en el servidor.
- El vínculo se guarda en `inspecciones_mantenimiento` y no en `inspecciones`. Esa tabla es inmutable y está protegida
  con triggers, y la huella de integridad de cada inspección no cambia.
- La inspección conserva su firma, sus respuestas, sus fotos y sus hallazgos como cualquier otra.

## 4. Fuera de esta etapa

- Exigir el permiso en órdenes de trabajo M5 y en tareas de proyectos.
- Vigencia horaria del permiso (por ejemplo, válido solo por turno).
- Aprobación del permiso por un tercero antes de iniciar.

## 5. Pruebas

`tests/Feature/Inspecciones/PermisoTrabajoTest.php`:

- marcar la plantilla: solo con tipo de activo y por quien la gestiona;
- sin permiso no se inicia ni se registra tiempo; con uno no conforme sigue bloqueado; con uno conforme se inicia;
- el vínculo exige el mismo activo y a quien puede ejecutar; un permiso de otro mantenimiento no sirve.

La inmutabilidad de `inspecciones` (`InspeccionesTest`) sigue verificada.
