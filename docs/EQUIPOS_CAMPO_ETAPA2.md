# Equipos de campo — etapa 2

Continúa `docs/EQUIPOS_CAMPO_ETAPA1.md` con la §3.2 de `docs/PROPUESTA_ADQUISICIONES_INVENTARIO_CAMPO.md`: cuadrillas,
ausencias y carga de trabajo. Migración nueva y aditiva: `2028_12_09_000001_crear_cuadrillas_y_ausencias`.
«Cuadrilla» y «líder» no son roles nuevos.

## 1. Cuadrillas

- `cuadrillas`: código permanente, nombre, área permanente, proceso opcional y estado.
- `cuadrilla_integrantes`: alta y baja con fecha y responsable, y marca de líder.
- **Gestión**: la hace un Supervisor del área. Los demás consultan según su alcance:
  - el Administrador, todas;
  - el Supervisor, las de sus áreas;
  - el Auditor, las de áreas con algún proceso asignado;
  - el Operador, solo la suya.
- **Integrante**: un Operador del área, o un Supervisor que la supervisa, activo. Si la cuadrilla tiene proceso, debe
  tenerlo asignado.
  - **Una persona integra una sola cuadrilla a la vez** (restricción única `vigente_user_id`).
  - **Retirar** cierra la pertenencia y la conserva en «Integrantes anteriores».
- **Un líder vigente como máximo.** Designar otro quita la marca al anterior.
- Solo se inactiva una cuadrilla sin integrantes vigentes.

## 2. Ausencias

- Tipos: vacaciones, incapacidad, capacitación o permiso. Fechas civiles con ambos días incluidos, hasta 366 días.
- Las registra y anula, con motivo, un Supervisor de alguna área de la persona. **Nadie registra la suya**: la de un
  supervisor la registra otro.
- No se solapan con otra ausencia vigente de la misma persona (fila de usuario bloqueada). No se editan: se anulan,
  y una ausencia anulada ya no ocupa esas fechas.
- **Privacidad**: el tipo y la nota solo los ven la persona y sus supervisores. El Administrador y el Auditor ven el
  período como «Ausente». La auditoría no copia el tipo ni la nota. El formulario pide no anotar diagnósticos.
- «Mi jornada» avisa a la persona si hoy figura como ausente. No le impide registrar tiempo, porque la ausencia
  puede ser de medio día.

## 3. Carga de trabajo semanal

`/carga-trabajo`, solo consulta. Muestra el personal de campo visible: Operadores y Supervisores activos del alcance
del actor. Se puede filtrar por cuadrilla; una cuadrilla ajena se ignora sin revelar si existe.

- **Por día**:
  - los trabajos planificados: tareas sin completar por fecha prevista, y mantenimientos programados o en ejecución
    por fecha programada, de los que la persona es responsable;
  - las horas registradas con el cronómetro;
  - la ausencia.
- **Avisos**:
  - **ámbar**: más de `campo.trabajos_por_dia` trabajos en el día (4, provisional);
  - **rojo**: trabajo planificado en un día de ausencia.
- **Totales**: por persona (semana y atrasadas) y por cuadrilla (trabajos, horas, avisos y ausentes hoy).
- `config/campo.php` fija `horas_jornada` en 8 y `trabajos_por_dia` en 4, sin variables de entorno.

## 4. Navegación

- Entrada «Cuadrillas» en *Gestión de equipos de campo*, entre «Tareas» y «Calendario», con pestañas Cuadrillas ·
  Carga de trabajo · Ausencias.
- La ven los cuatro roles, con el alcance de cada uno.

## 5. Fuera de esta etapa

- **Asignar una tarea a una cuadrilla** para que el líder la reparta: requiere ampliar las tareas de trabajo, cuyas
  Etapas 1–3 aún no están integradas. Hoy se reparte reasignando el responsable desde la tarea o el mantenimiento,
  con los permisos actuales.
- Estimación de horas por trabajo: la carga cuenta trabajos, no horas planificadas, porque las tareas no tienen
  duración estimada.

## 6. Pruebas

`tests/Feature/Campo/EquiposCampoEtapa2Test.php`:

- cuadrillas, integrantes, líder único, una cuadrilla por persona, historial y permisos;
- ausencias sin solapes, sin registro propio, privacidad del tipo y anulación;
- carga semanal con sobrecarga, trabajo en ausencia, atrasadas, totales por cuadrilla y alcance.
