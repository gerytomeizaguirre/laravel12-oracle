# SIGO — Versión reducida: infraestructura crítica

**Estado:** aprobado el 2026-12-06. Este documento es la referencia oficial de la reestructuración en la rama
`feature/sigo-reducido`. Donde contradiga el diseño anterior de SIGO (`ARQUITECTURA_SIGO.md`, `REQUERIMIENTOS_SIGO.md`,
`PLAN_DESARROLLO.md` y los documentos de fase), prevalece este documento.

## Definición

SIGO es una plataforma web especializada en la administración y gestión de infraestructura crítica. Busca garantizar
su disponibilidad y continuidad operativa mediante:

- la planificación, ejecución y seguimiento de mantenimientos preventivos, correctivos y predictivos;
- la gestión de proyectos para crear o ampliar infraestructura;
- el control de materiales y compras;
- la administración del presupuesto anual institucional.

Todo con trazabilidad completa.

## 1. Alcance

Los módulos sobrantes se eliminan del código y de la base de datos; no se ocultan. Algunas de sus funciones se
conservan dentro de otros módulos: por ejemplo, la verificación de calidad pasa al mantenimiento.

| Se conserva o se integra | Se elimina |
|---|---|
| Infraestructura crítica (eje principal) | Áreas y subáreas |
| Activos y equipos | Procesos |
| Mantenimientos: preventivo, correctivo y predictivo | Cuadrillas |
| Proyectos para crear infraestructura nueva o dentro de una existente (interno, externo e híbrido) | Órdenes de trabajo y actividades independientes |
| Tickets y reporte de fallas por QR | Catálogo de actividades anterior |
| Presupuesto anual institucional | Recursos y reservas independientes |
| Materiales: inventario por infraestructura, compras y reclamos | Inspecciones y plantillas de inspección |
| Tareas dentro de mantenimientos y proyectos | «¿Qué vas a trabajar hoy?» |
| Auditoría, notificaciones y verificación en 2 pasos | Plazos SLA |
| Reportes centralizados, con exportación a Excel | Encuesta de satisfacción |

## 2. Organización

Cada infraestructura crítica tiene:

- un **Supervisor responsable** (titular único);
- **operadores** asignados;
- **activos**;
- **presupuesto anual**;
- **inventario propio**;
- **historial de mantenimiento**.

Los proyectos de infraestructura nueva, al cerrarse, incorporan la infraestructura con sus activos y su Supervisor.

## 3. Roles

Siguen siendo cuatro roles fijos.

| Rol | Responsabilidad |
|---|---|
| **Administrador** | Administra el sistema: infraestructuras, usuarios, roles y la infraestructura base de cada operador. Designa al Supervisor responsable, a su sustituto temporal y al Supervisor financiero. Crea y recibe los proyectos de infraestructura nueva. Gestiona la configuración. **No ve importes.** |
| **Supervisor de infraestructura** | Responsable único de sus infraestructuras: activos, mantenimientos (los planifica y aprueba), proyectos dentro de su infraestructura, tareas y asignación de operadores, inventario, aprobación de las solicitudes de materiales y compras, reclamos, presupuesto asignado y préstamos de operadores. **Nunca aprueba en una infraestructura que no es suya.** |
| **Supervisor financiero** (designación exclusiva sobre un Supervisor) | Distribuye el presupuesto institucional, gestiona las reasignaciones, confirma pagos y reembolsos, controla los movimientos y supervisa el cierre anual. **No puede ser responsable de una infraestructura.** |
| **Operador** | Tiene una sola infraestructura base. Ejecuta sus tareas: avances, evidencias, tiempos, observaciones y resultados. Solicita materiales y compras desde la tarea, devuelve sobrantes y reporta fallas y materiales defectuosos. **Nunca aprueba lo suyo.** |
| **Auditor** | Consulta y fiscaliza todas las infraestructuras, incluidas las finanzas, sin modificar ningún registro. |

Los contratistas son registros asignables a tareas de proyecto; no tienen cuenta de usuario.

## 4. Matriz de permisos

- «Propias»: infraestructuras de las que es responsable o que tiene a cargo como sustituto.
- «Asignadas»: tareas donde figura como operador.

| Acción | Admin. | Supervisor | Sup. financiero | Operador | Auditor |
|---|---|---|---|---|---|
| Registrar y editar infraestructuras críticas | Sí | Consulta (propias) | Consulta | — | Consulta |
| Usuarios, roles y verificación en 2 pasos | Sí | — | — | — | Consulta |
| Designar Supervisor responsable o sustituto (con fechas) | Sí | — | — | — | Consulta |
| Designar Supervisor financiero | Sí | — | — | — | Consulta |
| Asignar la infraestructura base de un operador | Sí | — | — | — | Consulta |
| Registrar activos y lecturas de medición | — | Sí (propias) | — | Lecturas en sus tareas | Consulta |
| Reportar una falla (ticket o QR) | Sí | Sí | Sí | Sí | — |
| Evaluar el ticket y generar el correctivo o descartarlo con motivo | — | Sí (propias) | — | — | Consulta |
| Planificar, aprobar y programar mantenimientos | — | Sí (propias) | — | — | Consulta |
| Crear tareas y asignar operadores | — | Sí (propias) | — | — | Consulta |
| Ejecutar tareas: avance, evidencias, tiempos y resultados | — | Sí (propias) | — | Sí (asignadas) | Consulta |
| Solicitar materiales o compras desde una tarea | — | — | — | Sí (asignadas) | Consulta |
| Autorizar entrega de materiales o compras (no propias) | — | Sí (propias) | — | — | Consulta |
| Registrar consumo y devolver sobrantes | — | Sí (propias) | — | Sí (asignadas) | Consulta |
| Reportar material defectuoso | — | Sí | — | Sí | Consulta |
| Liberar o confirmar un lote bloqueado y autorizar reclamos | — | Sí (propias) | — | — | Consulta |
| Recibir compras (conforme, parcial o con defectos) | — | Sí (propias) | — | — | Consulta |
| Confirmar pagos y reembolsos | — | — | Sí | — | Consulta |
| Revisar la calidad y cerrar un mantenimiento | — | Sí (propias) | — | — | Consulta |
| Solicitar un operador prestado (destino) o autorizarlo (origen) | — | Sí (propias) | — | — | Consulta |
| Solicitar materiales a otra infraestructura (destino) o autorizarlos (origen) | — | Sí (propias) | — | — | Consulta |
| Distribuir el presupuesto, proponer reasignaciones y cerrar el ejercicio | — | — | Sí | — | Consulta |
| Aprobar (total o parcial) una reasignación que sale de su infraestructura | — | Sí (propias) | — | — | Consulta |
| Ver importes y estado de cuenta | — | Sí (propias) | Sí | — | Sí |
| Crear proyectos de infraestructura nueva, designar su responsable y recibirlos | Sí | — | — | — | Consulta |
| Crear, gestionar y recibir proyectos dentro de su infraestructura | — | Sí (propias) | — | — | Consulta |
| Planificar y ejecutar proyectos | — | Sí (a cargo) | — | Sí (asignadas) | Consulta |
| Asignar presupuesto a un proyecto de infraestructura nueva | — | — | Sí | — | Consulta |
| Ver predicciones y decidir un mantenimiento predictivo | — | Sí (propias) | — | — | Consulta |
| Reportes (los financieros, solo con permiso) | Sí, sin importes | Sí (propias) | Sí (finanzas) | Sus tareas | Sí |
| Bitácora de auditoría | Consulta | — | — | — | Consulta |
| Configuración general | Sí | — | — | — | Consulta |

## 5. Flujos

**Mantenimiento preventivo.**

1. El Supervisor elige el activo y define el plan (por ejemplo, trimestral).
2. Programa la fecha y define las tareas y los materiales previstos.
3. Aprueba el mantenimiento y asigna operadores, de su infraestructura o prestados.
4. Los operadores ejecutan sus tareas y registran evidencias, tiempos y consumo.
5. El Supervisor revisa la calidad con una lista de verificación. Si no es conforme, el mantenimiento vuelve a ejecución con observaciones.
6. El Supervisor lo cierra. El cierre actualiza el historial del activo y programa la siguiente ocurrencia.

**Mantenimiento correctivo.**

1. Cualquier usuario registra un ticket, también desde el QR del activo.
2. El Supervisor lo evalúa y genera el correctivo, o lo descarta con motivo.
3. El Supervisor define las tareas y asigna operadores.
4. Los operadores ejecutan y solicitan materiales si los necesitan.
5. El Supervisor revisa y cierra.
6. Al cerrarse el correctivo, el ticket queda resuelto y se actualiza el historial del activo.

**Mantenimiento predictivo.**

1. Se registran lecturas de cada activo: temperatura, horas de funcionamiento, vibración, entre otras.
2. Un proceso en Python, en el servidor, aplica regresión lineal al historial.
3. Si estima que se superará un umbral, genera un aviso de riesgo con fecha estimada y nivel de confianza.
4. El Supervisor decide si programa un mantenimiento predictivo, que sigue el mismo ciclo que los demás. La predicción nunca crea mantenimientos por sí sola.

**Proyecto (interno, externo o híbrido).**

| | Infraestructura nueva | Dentro de una infraestructura existente |
|---|---|---|
| Lo crea | El Administrador, que designa al Supervisor | El Supervisor de esa infraestructura |
| Presupuesto | Del institucional, asignado por el Supervisor financiero | Del presupuesto anual de esa infraestructura |
| Lo recibe | El Administrador | Su Supervisor |

- Cada tarea indica quién la hace: personal propio o contratista. Esa es la justificación del proyecto híbrido.
- Los proyectos externos e híbridos registran el contrato del contratista.
- Al cerrar un proyecto de infraestructura nueva, esta queda incorporada con sus activos y su Supervisor, y el saldo vuelve al presupuesto institucional.

**Solicitud de materiales.**

1. El operador la hace desde su tarea.
2. El Supervisor la autoriza total o parcialmente. Si no hay existencias, gestiona una compra o pide una transferencia.
3. El operador registra el consumo y devuelve los sobrantes.

**Compra.**

1. El operador la solicita desde su tarea.
2. El Supervisor la autoriza, la rechaza o la devuelve.
3. Se tramita la compra.
4. El Supervisor registra la recepción, que puede ser conforme, parcial o con defectos.
5. El Supervisor financiero confirma el pago por separado.
6. Cerrar una compra incompleta requiere autorización del Supervisor.

**Material defectuoso.**

- Si se detecta en la recepción, se separa ligado a la compra, el proveedor y el lote, y nunca entra al inventario disponible.
- Si se detecta durante una tarea, el operador lo reporta con evidencia y se bloquea todo el lote. Según dónde esté el material:
  - en inventario, no se entrega;
  - entregado sin usar, no se consume, y el operador lo devuelve y pide otro lote;
  - ya consumido sin fallas, no se toca.
- El Supervisor libera el lote o confirma el defecto y abre un reclamo.

**Reclamo a proveedor.**

1. Se abre ligado a la compra, el lote y la cantidad.
2. El proveedor responde con sustitución (ingresa un lote nuevo), reembolso o rechazo. El reembolso lo confirma el Supervisor financiero.
3. El Supervisor cierra el reclamo.

**Préstamo temporal de operador.**

1. El Supervisor de destino lo solicita, indicando el mantenimiento o proyecto y el período.
2. El Supervisor de origen lo autoriza. No puede autorizarlo si el operador tiene tareas pendientes en su infraestructura.
3. El préstamo es exclusivo: un operador no puede estar prestado a dos infraestructuras a la vez.
4. Antes del vencimiento se avisa a ambos supervisores. Al vencer, el operador regresa y sus tareas abiertas quedan para reasignar.
5. Las prórrogas las autoriza el Supervisor de origen.

**Sustitución temporal del Supervisor.**

1. El Administrador designa a otro Supervisor activo, que no puede ser el financiero, con fecha de inicio, fecha de fin y motivo.
2. Durante el período, el sustituto tiene las mismas facultades del titular.
3. La sustitución vence sola. Las prórrogas y el término anticipado los decide el Administrador.

**Presupuesto anual.**

1. El Supervisor financiero distribuye el presupuesto institucional entre las infraestructuras. Puede quedar un saldo sin distribuir.
2. Cada infraestructura tiene un estado de cuenta.
3. Las reasignaciones las propone el financiero. El Supervisor de origen las aprueba total o parcialmente, o las rechaza, y el financiero las ejecuta.
4. Al cierre anual, los saldos vuelven al presupuesto institucional.

**Plan de ejecución.**

- Muestra en el tiempo los mantenimientos, proyectos y tareas, con responsables, fechas, avances y atrasos.
- Lo pendiente o atrasado genera avisos en la campanita.

## 6. Estados y transiciones

| Objeto | Estados | Quién hace las transiciones |
|---|---|---|
| Ticket | Registrado, En evaluación, Con mantenimiento, Resuelto, Descartado | Supervisor: evalúa, genera el correctivo o descarta con motivo. Se resuelve al cerrarse su correctivo. |
| Mantenimiento | Planificado, Aprobado, En ejecución, En revisión, Cerrado, Cancelado | Supervisor: aprueba, inicia, revisa (devuelve a ejecución si no es conforme), cierra o cancela con motivo. El preventivo, al cerrar, programa el siguiente. Eliminación lógica. |
| Tarea | Pendiente, En progreso, Completada, Reabierta | Operadores asignados: avanzan y completan. La revisión no conforme reabre. Eliminación lógica. |
| Solicitud de materiales | Solicitada, Autorizada, Autorizada parcial, Rechazada, Entregada, Cerrada | Operador: solicita. Supervisor: decide y entrega. Se cierra con consumo y devolución. |
| Compra | Solicitada, Autorizada, Rechazada, Devuelta, En trámite, Recibida parcial, Recibida, Pagada, Cerrada | Supervisor: autoriza y recibe. Supervisor financiero: confirma el pago. |
| Material (por lote) | Disponible, Reservado, Entregado, Consumido, Bloqueado, Defectuoso, Pendiente de devolución | Un defecto bloquea el lote. Supervisor: lo libera o lo confirma como defectuoso. |
| Reclamo | Abierto, Enviado, Sustitución recibida, Reembolso confirmado, Rechazado, Cerrado | Supervisor: abre y cierra. Supervisor financiero: confirma el reembolso. |
| Transferencia de materiales | Solicitada, Autorizada, Autorizada parcial, Rechazada, Entregada, Recibida | Supervisor de destino: solicita. Supervisor de origen: autoriza. |
| Reasignación presupuestaria | Propuesta, Aprobada, Aprobada parcial, Rechazada, Ejecutada | Supervisor financiero: propone y ejecuta. Supervisor de origen: decide. |
| Préstamo de operador | Solicitado, Autorizado, Rechazado, Vigente, Prórroga solicitada, Finalizado | Supervisor de destino: solicita. Supervisor de origen: autoriza la solicitud y las prórrogas. Vence solo. |
| Sustitución de Supervisor | Programada, Vigente, Finalizada | Administrador: designa. Vence sola. |
| Proyecto | Creado, En planificación, En ejecución, En recepción, Cerrado, Cancelado | Según el tipo (ver flujo de proyecto). |
| Ejercicio presupuestario | Abierto, En cierre, Cerrado | Supervisor financiero. |

## 7. Menú lateral

| Sección | Contenido | Visible para |
|---|---|---|
| Dashboard | Estado de cada infraestructura, atrasos, riesgos predictivos y saldo (con permiso) | Todos |
| Organización | Infraestructuras, activos, operadores, préstamos y sustituciones | Administrador, Supervisor y Auditor |
| Mantenimiento | Preventivo, correctivo y predictivo; pendientes, tareas por ejecutar y atrasados | Supervisor, Operador y Auditor |
| Proyectos | Infraestructura nueva y proyectos dentro de una existente | Administrador, Supervisor, Operador asignado y Auditor |
| Plan de ejecución | Calendario de trabajos | Supervisor, Operador y Auditor |
| Materiales | Inventario, solicitudes, transferencias, compras y reclamos | Supervisor, Operador, Supervisor financiero (pagos) y Auditor |
| Finanzas | Presupuesto, distribución, estado de cuenta, reasignaciones y cierre anual | Supervisor financiero, Supervisor (lo suyo) y Auditor |
| Reportes | Tickets, historial, informes en Excel o PDF y desempeño | Todos, según su alcance |
| Seguridad y configuración | Usuarios, roles, designaciones, auditoría y parámetros | Administrador y Auditor (consulta) |

## 8. Plan de reestructuración

Cada etapa lleva pruebas automáticas y regresión completa. El commit, el push y el despliegue en sigo-pruebas (con
respaldo previo) se autorizan en cada caso. Hasta desplegar la nueva versión, sigo-pruebas conserva la versión anterior.

| Etapa | Contenido | Se verifica con |
|---|---|---|
| 0 | Visto bueno; respaldo de sigo-pruebas (`*antes-reestructuracion-20261206T080219Z*`); este documento | Hecho |
| 1 | Organización por infraestructura: Supervisor titular, operador con base única, Supervisor financiero exclusivo, sustitución y préstamo; nuevo control de acceso que reemplaza áreas, subáreas y procesos | Acceso de los cuatro roles y del financiero; cruces entre infraestructuras; sustitución y préstamo |
| 2 | Eliminación real de módulos (código, rutas, vistas, pruebas y tablas) | Regresión completa; recorrido de pantallas sin enlaces rotos |
| 3 | Mantenimiento como eje: tres tipos, ciclo de estados, tareas con varios operadores, revisión de calidad, cierre e historial; ticket y QR | Flujos preventivo y correctivo completos |
| 4 | Materiales: inventario por infraestructura y lote, solicitudes, consumo, devolución, defectuosos y bloqueo de lote, transferencias parciales | Bloqueo por lote; transferencia de 20 → 12 |
| 5 | Compras y reclamos: recepción parcial, pago separado, reclamos completos; proveedores y contratistas | Compra de 100: 70 conformes, 5 defectuosos, 25 pendientes |
| 6 | Finanzas: presupuesto institucional, distribución, estado de cuenta, reasignación parcial y cierre anual | Saldos cuadrados; Administrador sin importes |
| 7 | Proyectos de infraestructura nueva y dentro de una existente; interno, externo e híbrido | Proyecto que crea infraestructura y otro en una existente |
| 8 | Predictivo con Python en el servidor | Predicción sobre datos conocidos con su error |
| 9 | Menú nuevo, dashboard, plan de ejecución, reportes centralizados y guía de uso | Escenario de aceptación completo |

Entregas sugeridas en sigo-pruebas:

1. Tras la etapa 3.
2. Tras la etapa 6.
3. Tras la etapa 9.

## 9. Escenario de aceptación: falla de un UPS en el centro de datos

1. El Administrador registra el centro de datos y designa al Supervisor.
2. El Supervisor registra los servidores, el UPS y la climatización.
3. El Supervisor financiero asigna el presupuesto anual.
4. Un operador detecta una falla en el UPS y registra un ticket, o la reporta desde el QR.
5. El Supervisor genera el correctivo, define las tareas y asigna operadores.
6. El operador solicita baterías desde su tarea.
7. No hay existencias suficientes: se gestiona una compra.
8. Se reciben las baterías.
9. El Supervisor financiero confirma el pago.
10. Se entregan las baterías al operador.
11. El operador ejecuta el mantenimiento y registra evidencias y materiales consumidos.
12. El Supervisor revisa la calidad y cierra el mantenimiento.
13. El ticket queda resuelto y el historial del UPS se actualiza con su costo.
14. Las lecturas del UPS alimentan el análisis predictivo.
