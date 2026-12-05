# Equipos de campo — etapa 1

Primera entrega de equipos de campo de la propuesta `docs/PROPUESTA_ADQUISICIONES_INVENTARIO_CAMPO.md` (§3.1 y §3.3).
Migración nueva y aditiva: `2028_12_08_000001_crear_registros_tiempo`. No cambia los estados ni las transiciones de
tareas, mantenimientos ni órdenes.

## 1. «Mi jornada»

- Pantalla web pensada primero para el celular (`/mi-jornada`), en el menú *Gestión de equipos de campo* solo para
  Operador y Supervisor, que son quienes ejecutan trabajo.
- Lista el trabajo propio de hoy y lo atrasado:
  - las tareas de trabajo de las que es responsable, sin completar;
  - los mantenimientos de los que es responsable, programados o en ejecución.
- Cada tarjeta muestra el activo, su ubicación, el estado, el atraso y el tiempo trabajado hoy.
  - **Iniciar o Reanudar** pone en marcha el cronómetro.
  - **Registrar avance** abre la ficha del trabajo, donde se registran el avance, los materiales y la evidencia como hasta ahora.
- **Escanear QR**:
  - usa la cámara mediante el detector de códigos del navegador, sin dependencias externas;
  - solo sigue enlaces QR de la propia aplicación;
  - si no hay cámara o el navegador no lo admite, se escribe el código a mano (RF-108, la misma búsqueda autorizada de siempre).
- Sin modo sin conexión (D-09).
- Para Administrador y Auditor la página explica que su rol no ejecuta trabajo.

## 2. Registro de tiempo

`registros_tiempo` guarda tramos con inicio y fin. Cada tramo apunta a una tarea o a un mantenimiento, y guarda
también el mantenimiento o el proyecto de la tarea, para sumar horas por mantenimiento y por activo.

- **Inicia** quien puede ejecutar el trabajo: el responsable de la tarea o quien la gestiona (`TareaTrabajoPolicy::avanzar`),
  o quien ejecuta el mantenimiento (`MantenimientoPolicy::ejecutar`). Siempre es Operador o Supervisor; el
  Administrador y el Auditor no registran tiempo.
- **Sin solapes**: cada persona tiene como máximo un tramo en curso. Se garantiza con la fila de usuario bloqueada y
  la restricción única `abierto_user_id`. Para iniciar otro trabajo hay que pausar primero.
- **Pausar** cierra el tramo, con una nota opcional, y solo lo hace quien lo abrió. **Reanudar** abre un tramo nuevo.
- El cronómetro **no cambia el estado** del trabajo. Terminar una tarea o un mantenimiento sigue haciéndose en su ficha.
- **Anulación**: un tramo cerrado no se edita. Lo anula, con motivo, un Supervisor del área del trabajo distinto de
  quien lo registró. Queda en el historial.
- **Tiempos registrados** (`/registros-tiempo`):
  - cada persona ve sus tramos;
  - Supervisor, Auditor y Administrador ven también los del trabajo que pueden consultar;
  - se filtra por fechas, persona y estado.
- La ficha del mantenimiento muestra el total de horas-persona registradas.
- **Auditoría**: entidad `registro_tiempo` con las acciones `tiempo.iniciado`, `tiempo.pausado` y `tiempo.anulado`.
  La nota y el motivo no se copian.

## 3. Informes M11 (PDF y XLSX)

- **«Tiempo trabajado»** (`tiempo`): tramos cerrados y no anulados del período, con persona, área, mantenimiento o
  proyecto, tipo, tarea, activo, minutos y horas. Usa el mismo alcance que la consulta de tiempos.
- **«Confiabilidad por activo (MTTR y MTBF)»** (`confiabilidad`), para los activos visibles con actividad en el período:
  - **MTTR** = horas-persona del cronómetro en correctivos finalizados en el período ÷ número de esos correctivos.
    También se muestra la duración media de inicio a fin del correctivo.
  - **MTBF** = horas en servicio ÷ fallas. Las horas en servicio son el período, hasta hoy, menos las horas fuera de
    servicio no programadas. Las fallas son los períodos de indisponibilidad no programados iniciados en el período.
    Las paradas programadas no cuentan.

## 4. Fuera de esta etapa

- Cuadrillas, ausencias y carga de trabajo en el calendario (§3.2, etapa siguiente).
- Consumir materiales directamente desde la tarjeta: depende de las Etapas 1–3 de tareas, aún sin integrar. Hoy se
  hace desde la ficha del mantenimiento.
- Mapa y ubicación del técnico (D-32). Modo sin conexión (D-09).

## 5. Pruebas

`tests/Feature/Campo/EquiposCampoEtapa1Test.php`:

- «Mi jornada» y cronómetro sin solapes;
- anulación por otro supervisor del área con motivo;
- alcance de los tiempos;
- informes con datos conocidos: MTTR 1.5 h, MTBF 118 h y tramo anulado excluido.
