# Planificador del día y especialidades técnicas

Brecha del capítulo «Mantenimiento preventivo y planificación» del tour de referencia: un planificador con la agenda
del equipo y ajustes en pocos clics, filtrado por especialidad técnica. Completa `docs/EQUIPOS_CAMPO_ETAPA2.md`.
Migración nueva y aditiva: `2028_12_14_000001_crear_especialidades_tecnicas`.

## 1. Especialidades técnicas

- `especialidades`: catálogo con código permanente, nombre y estado, por ejemplo electricidad, refrigeración o
  fontanería. Lo mantiene el **Administrador**; una especialidad se desactiva y nunca se borra.
- `especialidad_usuario`: especialidades de cada persona de campo.
  - Las asigna **un Supervisor de esa persona** o el Administrador, nunca las propias.
  - Solo se asignan especialidades activas; las inactivas ya asignadas se conservan.
  - Se audita como `usuario.especialidades_actualizadas`.
- Página «Personal y especialidades» (`/personal-campo`), con el alcance de `PersonalCampo`.

## 2. Planificador del día (`/planificador`)

- Por cada persona de campo visible muestra:
  - los trabajos del día: tareas sin completar por fecha prevista, y mantenimientos programados o en ejecución por
    fecha programada;
  - su ausencia (el tipo solo para quien puede verlo), las horas registradas y los atrasados;
  - su cuadrilla, si es líder y sus especialidades.
- Navegación por día (anterior, hoy, siguiente) y filtros por **cuadrilla** y **especialidad**. Una cuadrilla ajena se
  ignora.
- Aviso cuando una persona ausente tiene trabajo ese día.

## 3. Reasignar

- **Arrastrar** una tarjeta sobre otra persona (`resources/js/campo.js`), o usar el selector «Reasignar a…» de la
  tarjeta, que funciona sin ratón y sin JavaScript.
- Las dos formas envían la **misma** solicitud a las rutas existentes:
  - `mantenimientos.responsable` (`GestionMantenimientos::asignarResponsable`);
  - `tareas-trabajo.responsable` (`GestionTareasTrabajo::reasignar`).
- Rigen las mismas reglas que en la ficha: quién puede reasignar y que el nuevo responsable sea un operador apto para
  el activo. Los errores se muestran en el planificador.
- Solo son arrastrables las tarjetas que el actor puede reasignar.

## 4. Carga semanal

La carga de trabajo semanal admite también el filtro por especialidad y enlaza al planificador del día.

## 5. Fuera de esta etapa

- Vista por horas (no hay hora planificada en tareas ni mantenimientos).
- Especialidad requerida por trabajo y sugerencia automática de responsable.

## 6. Pruebas

`tests/Feature/Campo/PlanificadorTest.php`:

- catálogo solo del Administrador;
- asignación por el Supervisor de la persona, nunca la propia ni por otros roles o áreas;
- una especialidad inactiva no se asigna pero se conserva;
- planificador con filtros, tarjetas arrastrables solo para quien puede reasignar y reasignación con la ruta existente
  que vuelve al planificador;
- aviso de ausencia y carga filtrada por especialidad.
