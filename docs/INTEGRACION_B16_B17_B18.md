# Integración de B-16, B-17 (parcial) y B-18 en SIGO-fase6

**Destino:** `feature/sigo-11-fase6-integracion` sobre `2abfb97`. Consolidado en el commit de código `d7d6fbc` (sin push ni merge).

**Orígenes** (intactos, ambos desde `2abfb97`):

| Worktree | Rama | Cambios | Contenido |
|---|---|---|---|
| `SIGO-b16-b18` | `feature/sigo-11-b16-b18` | 18 | B-16 parcial y B-18 |
| `SIGO-b17-auditoria` | `feature/sigo-11-b17-auditoria` | 19 | B-17 parcial y auditoría B-19–B-31 |

**Respaldo:** `C:\Docker_php8\SIGO-respaldos\integracion-b16-b17-b18-fase6-20261201-0845`. Contiene, por origen:

- inventario;
- parche de los cambios con seguimiento;
- copia de cada archivo;
- `MANIFIESTO.sha256`, verificado sin discrepancias.

## 1. Procedimiento

1. Se confirmaron HEAD, ramas y estados de los tres entornos.
2. Se generaron el respaldo y los manifiestos, y se verificaron.
3. Ensayo aislado (copia de `HEAD` más los dos orígenes): coincidió con los manifiestos archivo por archivo.
4. Revisión cruzada y tres ajustes de integración (§3).
5. Pruebas dirigidas y comprobaciones estáticas en el ensayo.
6. Transferencia a SIGO-fase6 de 39 archivos, idénticos por hash al ensayo.

No hubo coincidencias de ruta entre los orígenes: B-16/B-18 tocan tickets, indicadores y centro de mando; B-17 toca recursos, reservas y rutas. Las dos entregas solo coinciden en el documento de matriz, que solo modificó B-16/B-18.

## 2. Contenido incorporado

- **B-16 (PARCIAL).** Contenido incorporado:
  - `IndicadoresOficiales`;
  - centro de mando (sección «Indicadores del período»);
  - totales de R1 y R3;
  - pruebas y `AVANCE_B16_B18.md`.

  Siguen pendientes:
  - el inicio oficial del cierre técnico;
  - las marcas de atención y resolución de tickets (D-11 §4);
  - los indicadores que dependen de B-21 y B-25;
  - la ratificación del criterio de cumplimiento preventivo.
- **B-18 (implementada para procesos inactivos).** Contenido incorporado:
  - `ContinuidadTicket`;
  - los actos de continuidad en `TicketPolicy` y en las cinco acciones;
  - la auditoría `ticket.continuidad.*`;
  - el aviso en la ficha.

  Siguen documentadas como decisiones pendientes: áreas inactivas, reasignación sin reactivar y bloqueo de inactivación con tickets abiertos (`AVANCE_B16_B18.md` §2.3).
- **B-17 (PARCIAL; no habilita préstamos).** Contenido incorporado:
  - solicitud pendiente (`SolicitarPrestamoRecurso`, `PrestamoRecursoController`, `routes/prestamos.php`, `recursos/prestamos.blade.php`);
  - migración aditiva `2028_06_01_000001`;
  - bloqueo de reservas ordinarias entre procesos;
  - bloqueo de la entrega de reservas cruzadas heredadas.

  Siguen bloqueados: aprobación, rechazo, entrega, devolución y ocupación de capacidad por solicitudes pendientes. Siguen pendientes D-12 §8 y la distribución de funciones M9 (`AVANCE_B17_D12.md`).
- **Auditoría B-19–B-31.** `AUDITORIA_B19_B31_ETAPA_A.md` se incorporó íntegra, idéntica por hash al origen. Contiene:
  - las 13 brechas, con estado, referencias a código y pruebas;
  - los hallazgos;
  - el orden sugerido.

## 3. Ajustes de integración (no presentes en los orígenes)

| Archivo | Problema | Resolución |
|---|---|---|
| `app/Actions/Seguridad/RegistrarAuditoria.php` (compartido) | El evento `recurso.prestamo_solicitado` enviaba el campo `solicitud_prestamo` y el valor `solicitud_prestamo_id`, ausentes de las listas permitidas: se descartaban en silencio y la bitácora no identificaba la solicitud | Se añaden `solicitud_prestamo` (campos) y `solicitud_prestamo_id` (valores). Finalidad y token siguen excluidos |
| `database/migrations/2028_06_01_000001_solicitudes_prestamo_recursos_b17.php` | `down()` eliminaba la tabla aunque tuviera solicitudes | Reversión con conservación: se niega si hay filas (mismo criterio que B-11/B-13) |
| `tests/Feature/Integracion/InteraccionesB16B17B18Test.php` (nueva) | Faltaba cobertura cruzada | 4 pruebas (§4) |

## 4. Revisión cruzada

| Comprobación | Resultado |
|---|---|
| Préstamo para una orden de un proceso inactivo (incluso con un ticket en continuidad) | Rechazado; la reserva ordinaria también. El proceso no se reactiva |
| Préstamo de un recurso cuyo proceso de origen está inactivo | Rechazado; la solicitud previa se conserva pendiente |
| Reservas incompatibles y disponibilidad | La solicitud se rechaza si hay conflicto; una solicitud pendiente no reduce la disponibilidad |
| Indicadores de procesos inactivos | Las órdenes y tickets del proceso inactivo siguen contando (al corte) para quien conserva acceso; las solicitudes no alteran los indicadores |
| Acceso a indicadores por rol | Sin cambios respecto a B-16: alcance `visiblePara`; filtros ajenos rechazados |
| IDOR en solicitudes | Solo se listan las propias; una orden ajena, de otra área o de un proceso con acceso revocado da 403 o AuthorizationException |
| Facultades del Administrador | No solicita préstamos ni accede a `/prestamos`; no realiza actos de continuidad de tickets |
| Expedientes históricos | No se borra ni modifica historia: reservas cruzadas heredadas consultables y no entregables; tickets y vínculos conservados; reversión de la migración B-17 bloqueada con datos |

## 5. Riesgos y observaciones

- **Enumeración de recursos ajenos: corregida en la consolidación** (§7).
- **Facultades del Administrador en M9** (altas, reservas ordinarias, movimientos): se conservan. Su retirada depende de D-12 §8 y de B-30.
- La disponibilidad de la solicitud es orientativa; la futura aprobación debe revalidarla con bloqueos y certificarse en Percona.
- **Archivos compartidos modificados en esta integración:** `RegistrarAuditoria` (2 claves) y `routes/web.php` (un `require`, ya presente en B-17).

## 6. Prioridades de la siguiente ronda

Según la auditoría, se registran como prioritarias:

- **B-22 / B-30:** triage sin Administrador y facultades operativas indebidas del Administrador en M5/M6.
- **B-23 / B-24:** detalle económico y bitácora económica ocultos al Administrador, en un solo frente de proyección económica.

B-19 a B-31 no se programaron en esta integración.

## 7. Consolidación: revisión de exposición de recursos ajenos

**Política vigente.** Un Supervisor solo puede ver los recursos de sus áreas y de sus procesos asignados (`RecursoPolicy::view`, `Recurso::visiblePara`).

**Reproducción.** Con un recurso de otra área, la solicitud de préstamo respondía con mensajes y campos distintos de los de un código inexistente. Revelaba la capacidad (`cantidad`), la disponibilidad en el período, el estado técnico y la inactividad de su estructura. El error de período de la orden también distinguía un código existente de uno inexistente. Era una exposición no autorizada.

**Corrección mínima** (sin cambiar la lógica de préstamos):

- `SolicitarPrestamoRecurso` valida el período de la orden antes de buscar el recurso.
- Si el recurso no es visible para el solicitante, cualquier rechazo responde con `codigo_recurso` y el mismo texto que un código inexistente (`NO_DISPONIBLE`).
- Los recursos del propio alcance conservan sus mensajes específicos.
- `PrestamoRecursoController::store` muestra los rechazos de la acción en la bolsa de errores `prestamo`. Antes quedaban en la bolsa por defecto y el formulario no los mostraba.

**Residuo inherente al flujo.** Una solicitud aceptada confirma que el código existe y estaba disponible en el período. Eliminarlo exigiría registrar solicitudes sin comprobar disponibilidad, lo que cambia la lógica de B-17. Queda sujeto a D-12 §8.

**Prueba de regresión:** `tests/Feature/Recursos/PrivacidadSolicitudPrestamoB17Test.php`, con 2 pruebas. Cubre capacidad, disponibilidad, estado, estructura inactiva y período, por la acción y por HTTP, además de los mensajes del propio alcance.
