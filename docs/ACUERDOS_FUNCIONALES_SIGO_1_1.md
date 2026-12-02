# Acuerdos funcionales de SIGO 1.1 (34 decisiones)

**Fecha de registro:** 2026-12-01 (Ronda 0 de la Etapa A).

**Estado:** acordados funcionalmente con el responsable del proyecto. **No están ratificados formalmente por el asesor.** Este registro no autoriza programar: cada ronda requiere autorización expresa.

**Fuente:** auditoría funcional de solo lectura en `C:\Docker_php8\SIGO-respaldos\auditoria-funcional-34-decisiones`, que contiene la evidencia de código por decisión (`INFORME_34_DECISIONES.md`), las contradicciones (`CONTRADICCIONES_Y_DECISIONES_PENDIENTES.md`) y el plan (`PLAN_CIERRE_ETAPA_A.md`).

**Relación con los documentos de decisión:** estos acuerdos son posteriores a D-01 a D-12. Donde difieren, **prevalecen los acuerdos**, pendientes de ratificación:
- D-07 §4.4.4 (SLA), sustituido por los acuerdos 13 a 25;
- D-07 §4.4.7 (cierre sin intervención), sustituido por el acuerdo 24;
- D-03 §2.5 (correcciones de períodos), endurecido por el acuerdo 28.

Los documentos de decisión conservan su texto original con una nota de remisión a este registro.

## Estados de implementación

El estado describe el código de `feature/sigo-11-fase6-integracion` tras la Ronda 0.

| Estado | Significado |
|---|---|
| Implementado | El código cumple el acuerdo; faltan ratificación y certificación Etapa C. |
| Implementado con ajustes | El núcleo existe; queda una diferencia acotada. |
| Parcial | Falta una parte sustancial. |
| No implementado | No existe. |
| Contrario | El código aplica la regla contraria. |
| Por precisar | El acuerdo admite lecturas distintas; hace falta precisarlo antes de programar. |

## Registro

| N.º | Acuerdo | Brecha | Estado |
|---|---|---|---|
| 1 | El presupuesto institucional anual global se difiere a una versión posterior. En 1.1 siguen los presupuestos por orden, mantenimiento y proyecto. | — (diferido, §5 de CIERRE) | Implementado (no existe) |
| 2 | M11 incluye un informe anual institucional consolidado con datos existentes de M1 a M11, con consultas y exportaciones PDF/Excel, sin inventar indicadores. | B-32 | No implementado |
| 3 | El Auditor consulta información económica solo de los procesos asignados, en solo lectura. | B-01, B-23 | Implementado |
| 4 | Los ajustes y devoluciones posteriores al cierre financiero son operaciones independientes vinculadas al original; el cierre confirmado es inmutable. | B-08 | Implementado con ajustes (mecanismo D-22 bloqueado hasta decidir D-23) |
| 5 | El Administrador conserva las funciones administrativas, pero no decide en mantenimiento, proyectos, contratos ni movimientos económicos. Esas facultades son de Supervisores autorizados, con separación de funciones. | B-23, B-30, B-17 | Parcial |
| 6 | Un ticket puede reabrirse durante 168 horas desde su cierre, solo por el solicitante autorizado. Una orden finalizada no se reabre; se usa un ticket nuevo vinculado. | B-19 | Implementado (7 días de 24 h) |
| 7 | Una conformidad invalidada no cuenta como primera resolución válida y se conserva en el historial. | B-27 | Contrario |
| 8 | La fecha oficial de resolución es la de la primera conformidad válida verificada independientemente, no la de la propuesta. | B-27, B-16 | Parcial |
| 9 | Si el solicitante reabre con una rectificación pendiente, la solicitud queda «Sin objeto por reapertura», sin duplicar el ciclo. | B-28 | No implementado |
| 10 | La primera atención histórica se mide desde el registro original hasta la primera atención real, aunque haya habido un cierre administrativo. Además se mide desde cada reapertura hasta la siguiente atención. | B-27 | Parcial |
| 11 | Tras una conformidad invalidada o rectificada, verifica un Supervisor distinto del anterior. El ejecutor no verifica su trabajo. Las designaciones excepcionales entre áreas exigen alcance, motivo, vigencia y auditoría. | B-28, B-11 | Parcial |
| 12 | Los tickets existentes pueden continuar y finalizarse con un proceso inactivo, con actores autorizados. No se crea trabajo ordinario nuevo en ese proceso. | B-18, B-20 | Implementado con ajustes |
| 13 | Cada proceso tiene un calendario SLA configurable, laboral o 24/7. | B-21 | No implementado |
| 14 | El SLA comienza en la creación original del ticket y usa el calendario correspondiente; la clasificación no reinicia el reloj. | B-21 | No implementado |
| 15 | Los plazos de primera atención y de resolución se configuran por proceso y prioridad. Sin parámetros aprobados se muestra «SLA no configurado». | B-21 | No implementado |
| 16 | Un Supervisor propone calendarios y plazos y otro Supervisor independiente y autorizado los aprueba. El Administrador gestiona designaciones, no parámetros. | B-21 | No implementado |
| 17 | Los cambios generales no son retroactivos: cada ticket conserva la versión vigente en su clasificación válida. | B-29 | No implementado |
| 18 | Un cambio de prioridad recalcula el SLA sin reiniciar el reloj y con la versión ya asignada; se conserva el historial y no hay incumplimientos retroactivos artificiales. | B-29 | No implementado; por precisar la regla de corte |
| 19 | Se admiten pausas justificadas y aprobadas independientemente solo en el SLA de resolución. La primera atención no se pausa y las demoras internas no justifican suspensiones. | B-21 | No implementado |
| 20 | Una pausa aprobada descuenta desde su solicitud registrada si la causa está acreditada; una rechazada no descuenta. | B-21 | No implementado |
| 21 | La pausa termina con un evento verificable. Corregirla retrospectivamente exige evidencia y revisión independiente. | B-21 | No implementado |
| 22 | Un ticket puede resolverse con una pausa pendiente; su resultado SLA queda provisional hasta la decisión. | B-21 | No implementado |
| 23 | Cada reapertura crea un ciclo SLA nuevo y conserva los anteriores y los indicadores desde el registro original. | B-21, B-29 | No implementado (los ciclos de B-27 son la base) |
| 24 | Un cierre legítimo sin intervención técnica tiene la clasificación administrativa «No aplica», sin atención ni resolución técnica ficticias. | B-20, B-21 | Parcial |
| 25 | Cada proceso puede configurar umbrales de alertas SLA internas, sin notificaciones push externas. | B-21 | No implementado |
| 26 | La indisponibilidad se registra solo cuando el activo realmente no puede usarse, por causas planificadas o imprevistas. Una orden no la genera por sí sola. | B-25 | Implementado |
| 27 | Las intervenciones se vinculan explícitamente a los períodos cuando corresponde, sin suponer duraciones iguales. Se confirma: mismo activo, superposición temporal, períodos abiertos admitidos y minutos legados conservados sin conversión ni suma. | B-26 | Implementado (integrado en la Ronda 0) |
| 28 | Corregir un período de indisponibilidad exige evidencia, aprobación independiente y conservación de los valores anteriores. | B-25 | Parcial (se conservan los valores; faltan evidencia y aprobación) |
| 29 | El acceso a los documentos depende del proceso, la función y la clasificación de seguridad del archivo. | B-15 | Parcial (la clasificación no limita el acceso) |
| 30 | Los documentos corregibles conservan versiones; las evidencias de verificación, resolución y auditoría no se sobrescriben. | B-15 | Implementado con ajustes |
| 31 | Compartir documentos entre procesos exige autorización del Supervisor del proceso propietario, con destinatario, propósito, alcance, vigencia y revocación. | B-33 | No implementado |
| 32 | Se permite el cierre operativo con obligaciones económicas pendientes; el cierre financiero definitivo sigue bloqueado hasta resolverlas. | B-08, M5 | Por precisar: la finalización exige hoy el cierre financiero |
| 33 | La consulta del informe anual exige designación expresa y no concede acceso económico global al Administrador, al Auditor ni a nadie. | B-32 | No implementado |
| 34 | Los informes anuales conservan fecha de corte, parámetros, resultados y versiones reproducibles; las correcciones no sobrescriben en silencio. | B-32 | No implementado |

## Acuerdos complementarios confirmados en la Ronda 0

- **B-26:** confirma lo indicado en el acuerdo 27. Estado: **IMPLEMENTADA Y PROBADA — CIERRE FUNCIONAL DE ETAPA A**, con la certificación Percona 8.4 pendiente (Etapa C). Las correcciones retrospectivas y su aprobación independiente pertenecen a B-25.
- **B-31, opción B:**
  - el Administrador solo asigna área y proceso a los proveedores históricos sin alcance, mediante un acto administrativo auditado;
  - el tipo lo fija un Supervisor con designación contractual vigente, sin deducirlo del nombre, con versión, motivo, responsable, auditoría y homologación;
  - no se formalizan contratos con proveedores que incumplan los requisitos.

  El flujo administrativo **no está programado** y B-31 sigue PARCIAL. Los documentos mínimos por tipo siguen pendientes de definición institucional.

## Precisiones pendientes antes de programar

| Id | Asunto | Afecta |
|---|---|---|
| C-03 | Qué es «cierre operativo»: ¿la finalización o el cierre técnico (recepción M5.4 conforme)? | Acuerdo 32; M5 y M10 |
| C-07 | Si clasificar, asignar o cerrar sin intervención un ticket **existente** en un proceso inactivo es «trabajo ordinario nuevo» | Acuerdo 12 |
| C-12 | Regla de corte al subir la prioridad cuando ya pasó el nuevo plazo | Acuerdo 18 |
| C-13 | Si un ticket «No aplica» que se reabre y recibe atención real entra en el indicador de primera atención | Acuerdos 10 y 24 |
| C-21 | Alcance económico y otorgante de la designación del informe anual | Acuerdo 33 |
