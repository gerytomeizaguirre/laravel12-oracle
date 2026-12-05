# Plazos de atención de tickets (SLA)

Brecha identificada al comparar SIGO con el tour de la plataforma de referencia: estado SLA en la lista de solicitudes
y metas por prioridad. **D-34, adoptada provisionalmente y pendiente de ratificar** (completa la meta de tiempos que
D-11 §4 dejaba pendiente). Migración nueva y aditiva: `2028_12_10_000001_crear_politicas_sla`. No modifica tickets ni
su flujo.

## 1. Política por prioridad

- `politicas_sla`: horas de respuesta y de resolución por prioridad (baja, media, alta, crítica), de 1 a 8760, con la
  resolución mayor o igual que la respuesta.
- Versiones **inmutables**, vigentes desde su registro. Cambiar los plazos registra otra versión.
- Las registra el **Administrador** (catálogo institucional), con motivo. Los demás roles las consultan en
  `/politicas-sla`, enlazada desde la bandeja de tickets.
- Cada ticket usa **la versión vigente cuando se fijó su prioridad** (al clasificarlo). Una versión nueva no cambia los
  tickets ya clasificados.
- No se cargan valores en la migración: hasta que el Administrador los registre, los tickets aparecen «Sin plazo».

## 2. Cómo se mide

Se usan las mismas marcas reales que los tiempos oficiales del ticket (`IndicadoresTicket`, B-27 y D-07), en horas
naturales (24×7) desde el **registro** del ticket.

- **Respuesta**: primer paso de «asignado» a «en atención».
- **Resolución**: la propuesta que el solicitante verificó conforme (primera verificación válida, `CiclosTicket`).
  - Si la propuesta espera la verificación, se evalúa «por verificar» con su propio instante: la espera del
    solicitante no penaliza.
  - Si la devuelven, el reloj sigue corriendo hasta la nueva propuesta.
- **Estados**:
  - *en plazo*;
  - *en riesgo*: consumido el 75 % del plazo sin la marca;
  - *cumplido*;
  - *incumplido*: la marca llegó tarde, o venció sin marca;
  - *no aplica*: por ejemplo, un cierre sin intervención no tiene primera atención;
  - *sin plazo*: sin prioridad, o sin política vigente al clasificar.
- El ticket muestra el peor estado de sus dos metas.

## 3. Dónde se ve

- **Bandeja de tickets**, unificada e interna: semáforo por ticket y vencimiento de la resolución.
- **Ficha del ticket**: sección «Plazos de atención (SLA)» con meta, vencimiento, marca registrada y estado de cada
  meta. Los tiempos registrados existentes se conservan.
- **Avisos al iniciar sesión** (`AvisosSla`):
  - `sla.riesgo` y `sla.vencido` para el responsable y los Supervisores del área con el proceso;
  - solo tickets abiertos y clasificados, como máximo 50;
  - una sola vez por ticket, meta, situación y persona;
  - sin tareas programadas ni canales externos.
- **Informe M11 «Cumplimiento de plazos (SLA)»** (`sla`), en PDF y XLSX:
  - incluye los tickets clasificados visibles registrados en el período, filtrables por área y proceso;
  - totales: tickets con plazo, porcentaje de respuesta y de resolución cumplidas, abiertos vencidos y en riesgo.

## 4. Auditoría y seguridad

- Entidad `politica_sla`, acción `sla.politica_registrada`. El motivo no se copia a los valores.
- El alcance de los tickets no cambia: la ficha, la bandeja, los avisos y el informe usan `Ticket::visiblePara` y las
  Policies existentes.

## 5. Fuera de esta etapa

- **Horario hábil y feriados**: el reloj usa horas naturales. Un calendario institucional queda pendiente.
- **Metas por tipo de ticket o por proceso**: la política es solo por prioridad.
- **SLA en órdenes de trabajo y planes preventivos**: las órdenes ya tienen fecha límite propia. Los mantenimientos correctivos tienen plazos desde `docs/SLA_MANTENIMIENTOS.md`.
- **Escalamiento automático y avisos sin inicio de sesión**: requieren tareas programadas, que hoy no están activas
  en ningún entorno.

## 6. Pruebas

`tests/Feature/Tickets/SlaTicketsTest.php`:

- políticas solo del Administrador, versionadas, inmutables y auditadas;
- cumplimiento con las marcas oficiales y la versión vigente al clasificar, riesgo al 75 %, «por verificar» y
  devolución que reanuda el reloj;
- avisos idempotentes y con alcance;
- informe con porcentajes y descarga en PDF y XLSX.
