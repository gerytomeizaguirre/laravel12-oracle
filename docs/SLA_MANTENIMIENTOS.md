# Plazos de atención (SLA) en mantenimientos correctivos

Brecha «SLA en órdenes de trabajo» del tour de referencia. Extiende `docs/SLA_TICKETS.md` (D-34, provisional y
pendiente de ratificar) a los mantenimientos correctivos. Migración nueva y aditiva:
`2028_12_16_000001_agregar_sla_mantenimientos`.

- `politicas_sla.ambito`: `ticket` (las versiones existentes) o `mantenimiento`.
- `mantenimientos.prioridad` y `prioridad_fijada_at`: opcionales, sin valores retroactivos.

Son columnas nulas o con valor por defecto, sin claves foráneas, así que no reconstruye tablas.

## 1. Políticas por ámbito

- En `/politicas-sla`, el Administrador registra los plazos por **ámbito** (tickets o mantenimientos correctivos) y
  prioridad.
- Las versiones son inmutables, como en los tickets, y cada ámbito tiene las suyas.
- Auditoría `sla.politica_registrada`, ahora con el ámbito.
- No se cargan valores en la migración.

## 2. Prioridad del correctivo

- El formulario del mantenimiento **correctivo** tiene una prioridad opcional. Se puede fijar o cambiar al editar la
  programación, mientras esté programado.
- En preventivos y predictivos la prioridad se ignora: se rigen por su fecha programada.
- `prioridad_fijada_at` guarda cuándo se fijó la prioridad. El mantenimiento usa **la versión vigente en ese
  momento**; una versión posterior no lo cambia.

## 3. Cómo se mide (`SlaMantenimiento`)

- Horas naturales desde el **registro** del mantenimiento, igual que en los tickets.
- **Respuesta**: inicio de la ejecución (`iniciado_at`). Incluye el permiso de trabajo cuando se exige.
- **Resolución**: finalización (`finalizado_at`).
- Mismos estados y umbral que en los tickets (`EstadoSla`, en riesgo al 75 %). Un mantenimiento cancelado o eliminado
  sin la marca queda «no aplica».

## 4. Dónde se ve

- **Ficha del mantenimiento**: sección «Plazos de atención (SLA)» con el vencimiento, el registro y el estado de cada
  meta.
- **Lista de mantenimientos**: semáforo «SLA» bajo el estado.
- **Avisos al iniciar sesión** (`AvisosSla`):
  - `sla.mantenimiento_riesgo` y `sla.mantenimiento_vencido`, para el responsable y para el Supervisor dentro de su
    alcance (`Mantenimiento::visiblePara`);
  - una sola vez por mantenimiento, meta, situación y persona.
- **Informe M11 «Cumplimiento de plazos de mantenimientos (SLA)»** (`slamantenimientos`), en PDF y XLSX:
  - filas por correctivo con prioridad registrado en el período;
  - totales: correctivos con plazo, porcentaje de inicio y de finalización cumplidos, abiertos vencidos y en riesgo.
- **Catálogo de reportes**: la página `/reportes` muestra todos los reportes disponibles para la cuenta. Los que no tienen categoría
  asignada aparecen en «Otros reportes», así ninguno queda oculto.

## 5. Fuera de esta etapa

- Horario hábil y feriados.
- Plazos para las órdenes de trabajo M5 (`operaciones`), que conservan su fecha límite propia.
- Prioridad heredada del ticket de origen.
- Escalamiento automático sin inicio de sesión.

## 6. Pruebas

`tests/Feature/Mantenimiento/SlaMantenimientosTest.php`:

- políticas por ámbito, solo del Administrador y auditadas;
- correctivo en plazo, en riesgo con avisos idempotentes y con alcance, inicio cumplido y finalización tardía;
- informe con porcentajes y alcance de otra área;
- prioridad ignorada en preventivos;
- «sin plazo» sin prioridad;
- versión vigente al fijar la prioridad al editar;
- prioridad inválida rechazada.
