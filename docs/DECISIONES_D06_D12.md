# Decisiones D-06 y D-12 (y ajuste de D-02 en M9) — propuesta funcional consolidada

**Estado:** acordadas funcionalmente con el usuario; **pendientes de ratificación formal** por el asesor. No
autorizan desarrollo, migraciones ni cambios sobre datos: cada fase de implementación requiere autorización
separada (`REQUERIMIENTOS_SIGO.md` §7). Se aplican los principios comunes de `DECISIONES_D04_D05_D07.md` §1: cuatro
roles fijos, designaciones auditadas, separación de funciones por operación, decisiones ligadas a versión, sin
borrado y sin aprobación automática.

## 1. Acuerdos confirmados por el usuario

| Decisión | Resolución |
|---|---|
| D-06 — Administrador | Deja de crear, modificar, homologar y formalizar proveedores, contratos y garantías como operaciones de negocio. Conserva sus funciones administrativas y la asignación de designaciones. |
| D-12 — Préstamos entre procesos | Un recurso del proceso P usado en una orden del proceso Q requiere autorización independiente, aunque ambos pertenezcan a la misma área. |
| D-02 — Auditor en M9 | Solo consulta recursos y movimientos dentro de sus procesos asignados expresamente. Sin acceso global implícito. |
| D-12 — Administrador en M9 | Administra usuarios, designaciones y la asignación institucional del área custodia, sin permisos operativos ni facultades automáticas (§3.4). |
| D-12 — Catálogos, custodia y reservas | Categorías y tipos siguen como enums fijos; custodia institucional por área, sin responsable permanente; reservas solo por Supervisores autorizados (§3.5). |

## 2. D-06 — Proveedores, contratos y garantías

### 2.1 Designaciones contractuales

Asignadas por el Administrador a usuarios con rol **Supervisor**, con ámbito, vigencia y motivo, y auditadas. Una
persona puede acumular designaciones compatibles, pero nunca revisa ni aprueba su propia actuación.

| Designación | Responsabilidades |
|---|---|
| Gestor contractual | Registra proveedores, prepara expedientes, contratos, adendas, garantías y sus documentos. |
| Responsable contractual | Homologa proveedores y registra la formalización acreditada de contratos y adendas. |
| Revisor técnico independiente | Confirma entregables y obligaciones técnicas (M8, D-07). |
| Conciliador financiero | Comprueba las obligaciones económicas antes del cierre (D-05). |

### 2.2 Circuito

1. El gestor contractual registra el proveedor y prepara el expediente.
2. Un Supervisor con designación de responsable contractual, distinto del preparador, **homologa** al proveedor.
3. El gestor prepara el contrato y sus documentos.
4. El responsable contractual verifica y registra la **formalización** acreditada.
5. Las **adendas** crean una versión nueva y requieren otra formalización independiente.

### 2.3 Reglas

| Elemento | Regla |
|---|---|
| Proveedores | Personas individuales o empresas (tipo explícito). Datos personales mínimos (D-10). Sin cuentas ni acceso al sistema en 1.1. |
| Homologación | Decisión con motivo, fecha y **alcance explícito** (áreas o procesos en los que puede utilizarse). Habilitar un proveedor en varias áreas debe estar documentado y no da acceso a expedientes de otras áreas. Inhabilitar conserva el historial. |
| Contratos | Vinculados al proyecto y a su orden principal, sin duplicar órdenes. Una orden principal por proyecto en 1.1. |
| Formalización | La registra un Supervisor con designación contractual vigente, **distinto de quien preparó o modificó la versión del contrato**. Evidencias: documento contractual firmado de la versión actual, partes homologadas para el ámbito, vigencia, cobertura por compromisos activos cuando hay presupuesto y garantía cuando el contrato la exija. |
| Adendas | Versión N+1 que no sobrescribe la anterior; el contrato vuelve a borrador y exige nueva formalización independiente. |
| Efectos económicos | Si sube el valor, debe quedar cubierto por compromisos y puede exigir una nueva versión aprobada del presupuesto (D-04/D-05). Si baja, el saldo se libera según D-05. Si cambian entregables u obligaciones técnicas, interviene el revisor técnico. |
| Garantías | Obligatorias solo cuando el contrato las exija. Gestionadas por designación; se conservan `VersionGarantia` y su historial. |
| Recepción contractual | Mediante entregables y conformidades M8. Un contrato terminado no implica conformidad (D-05 §3.3). |
| Documentos | Según D-10 (clasificación contractual técnica o económica, versiones, auditoría de descargas). Sin otro sistema documental. |

### 2.4 Empresas, personas y cuentas de acceso (A-06, RF-105)

RF-105 («separar empresa, persona externa y cuenta de acceso») se refiere a cuentas de acceso al sistema, no a
cuentas bancarias. En SIGO 1.1:

- El proveedor puede ser una persona individual o una empresa (tipo explícito, §2.3).
- Un proveedor externo no recibe automáticamente un usuario de SIGO; los proveedores no tienen cuentas de acceso.
- Los usuarios internos mantienen los cuatro roles existentes; no se crea un portal de proveedores ni un quinto rol.
- La gestión de datos bancarios no forma parte de esta decisión.

### 2.5 Ejecución mixta por entregable (A-06, RF-063, RF-067, RN-12)

**Funcionalidad existente identificada en la revisión estática** (M8.3); sus pruebas de aceptación de 1.1 se
tratan aparte.

| Elemento | Comportamiento existente que se conserva |
|---|---|
| Modalidad del proyecto | `ModalidadProyecto`: interna, externa o mixta. |
| Ejecutor por entregable | `AsignacionEjecutor`: cada entregable tiene una asignación **interna** (usuario institucional) o **externa** (proveedor parte de un contrato del mismo proyecto), nunca ambas a la vez. La regla se refuerza en la base (CHECK en Percona, disparadores en SQLite). |
| Reasignación | Retirar la asignación (se desactiva conservando la historia) y crear otra; la fila no se edita. |
| Costos | Regla RN-12: sin duplicar costos entre ejecución interna y externa. |

No se crea otro mecanismo de asignación ni se permiten varias órdenes principales por proyecto.

## 3. D-12 — Recursos y reservas

### 3.1 Reglas según custodia

| Caso | Flujo |
|---|---|
| Recurso del proceso P → orden de P | Ordinario. |
| Recurso de P → orden de Q, misma área | Requiere aprobación independiente. |
| Recurso sin proceso → orden de su área | Ordinario. |
| Recurso de otra área | Autorización excepcional solo para esa reserva, sin acceso permanente al área propietaria. |

El aprobador tiene autoridad sobre el recurso de origen (Supervisor del área custodia con su proceso asignado, o
designación excepcional autorizada) y es independiente del solicitante. Si no hay personal suficiente, la reserva
queda pendiente y se notifica.

### 3.2 Ciclo de la reserva

| Elemento | Regla |
|---|---|
| Entrega anticipada | Se registra la fecha real y la autorización correspondiente. |
| Reprogramación | Se comprueba de nuevo la disponibilidad (y la aprobación si cambia el caso de §3.1); se conserva el historial de fechas. |
| Cancelación | La reserva anulada se conserva con actor y motivo. |
| Devolución | El responsable de custodia la registra con su **condición**: conforme, dañado o incompleto. |
| Devolución vencida | Permanece pendiente y genera un aviso interno; no se renueva automáticamente. |
| Daño | Una persona autorizada decide la disponibilidad (mantenimiento o fuera de servicio) y abre un ticket M7 cuando corresponda. |
| Pérdida | Recurso individual: fuera de servicio o inactivo con motivo. Recurso por cantidad: baja de unidades con motivo y autorización. |
| Cargos económicos | Ninguno automático en 1.1. |
| Consumibles y kits | Fuera de 1.1. No hay kits como agrupaciones reservables. La categoría «Materiales» existente se trata como recurso devolutivo; el consumo sin devolución no se modela. |
| Cuadrillas | Fuera de 1.1 (A-10): no se desarrolla una entidad de cuadrilla con integrantes, jefatura, disponibilidad y asignación colectiva. Las actividades siguen pudiendo asignarse a distintos Operadores o responsables con las funciones existentes. |

### 3.3 Auditor en M9

- Consulta recursos, reservas y movimientos de sus procesos asignados.
- **Recursos sin proceso:** no son visibles globalmente. El Auditor solo ve las reservas y movimientos vinculados a
  órdenes de sus procesos asignados, y el recurso únicamente en lo necesario para interpretarlos, sin revelar
  movimientos ajenos.

### 3.4 Distribución de funciones en M9

Mismo principio que M8 y M10: el Administrador administra el sistema, pero no toma decisiones operativas. Asignar la
custodia es una función administrativa; decidir una baja, una pérdida o un cambio de disponibilidad es una decisión
operativa de un Supervisor autorizado.

| Función | Responsable |
|---|---|
| Categorías y tipos de recursos | Enums fijos en 1.1 (§3.5); sin administración |
| Asignar o cambiar el área custodia | Administrador (acto administrativo) |
| Registrar y actualizar recursos físicos | Supervisor del área custodia o designado |
| Solicitar reservas | Exclusivamente Supervisor autorizado sobre la operación (§3.5) |
| Aprobar préstamos entre procesos o áreas | Supervisor designado del área custodia, independiente del solicitante |
| Registrar entregas y devoluciones | Supervisor del área custodia o designado |
| Declarar recursos dañados o perdidos y cambiar disponibilidad | Supervisor responsable, con evidencia y motivo |
| Consultar y auditar movimientos | Auditor, limitado a sus procesos asignados (§3.3) |

El Administrador no recibe facultades operativas automáticamente: no registra recursos físicos, no solicita
reservas, no autoriza préstamos, no registra entregas ni devoluciones y no declara pérdidas, daños o bajas.

### 3.5 Catálogos, custodia y reservas en SIGO 1.1

| Punto | Resolución |
|---|---|
| Categorías y tipos | `CategoriaRecurso` y `TipoRecurso` se mantienen como enums fijos; no se convierten en catálogos administrables. |
| Custodia institucional | `recursos.area_id` es la referencia institucional de propiedad y custodia. No se añade un responsable permanente por recurso. |
| Tenencia física | Quién entrega, recibe y devuelve cada recurso se registra en los movimientos de entrega y devolución existentes (M9.3), que identifican a las personas responsables durante cada préstamo. No se crea un segundo sistema de custodia. |
| Solicitud de reservas | Solo Supervisores autorizados. Ampliarla a Operadores requiere una decisión posterior. |

## 4. Matriz de incompatibilidades

| Quien… | No puede… |
|---|---|
| registra un proveedor o prepara su expediente | homologarlo |
| prepara o modifica una versión del contrato o adenda | formalizar esa versión |
| prepara o modifica una garantía | validarla como requisito de formalización |
| solicita una reserva en préstamo (entre procesos o áreas) | aprobarla |
| tiene rol Administrador | recibir designaciones contractuales ni crear, modificar, homologar o formalizar proveedores, contratos y garantías |
| tiene rol Administrador | registrar recursos, reservar, aprobar préstamos, registrar entregas o devoluciones ni declarar daños, pérdidas o cambios de disponibilidad |
| tiene rol Auditor | escribir o consultar fuera de sus procesos asignados |

Se aplican además las incompatibilidades financieras y técnicas de `DECISIONES_D04_D05_D07.md` §5.

## 5. Diferencias frente al código existente

| Aspecto | Estado actual | Cambio requerido |
|---|---|---|
| Proveedores | `ProveedorPolicy`: solo el Administrador crea y edita. Estado activo/inactivo; sin homologación, tipo ni alcance. | Gestión por gestor contractual; homologación independiente con alcance; tipo persona/empresa; retirar al Administrador. |
| Contratos | `ContratoPolicy` / `GestionContratos`: prepara y formaliza quien puede editar el proyecto (Administrador o Supervisor del área); `formalizado_por_id` puede ser el mismo autor. | Formalización por responsable contractual distinto de quien preparó o modificó la versión; retirar al Administrador; exigir garantía cuando el contrato la requiera y partes homologadas para el ámbito. |
| Adendas | Editar crea versión N+1 (`VersionContrato`), vuelve a borrador y exige formalizar. Cobertura por compromisos ya exigida. | Conservar; añadir la formalización independiente. |
| Garantías | `GarantiaContratoPolicy`: Administrador o Supervisor del área. Versionadas. | Permisos por designación; retirar al Administrador; conservar versiones. |
| Reserva en otro proceso | `CrearReserva` solo exige la misma área custodia; no compara el proceso de la orden con el del recurso. | Aprobación independiente cuando el recurso tiene proceso distinto al de la orden. |
| Reserva en otra área | Prohibida («Sin préstamos entre áreas»). | Autorización excepcional limitada a la reserva. |
| Devolución | Movimientos de entrega y devolución (M9.3), sin condición. Panel con devoluciones pendientes. | Condición de devolución, aviso de vencidas, decisiones de daño o pérdida. |
| Auditor en M9 | `RecursoPolicy`: consulta e historial globales. | Limitar a procesos asignados y a la relación explícita para recursos sin proceso. **Incoherencia con D-02 ya confirmada.** |
| Administrador en M9 | `RecursoPolicy::gestiona`: gestión global de recursos y reservas (registrar, editar, inactivar, reservar, entregar, liberar, cancelar). | Retirar los permisos operativos y conservar los administrativos (§3.4). |
| Catálogos de M9 | Categorías (`CategoriaRecurso`) y tipos (`TipoRecurso`) son enums fijos. | Ninguno en 1.1 (§3.5). |
| Custodia | Solo el área custodia (`recursos.area_id`); no existe responsable por recurso. Los movimientos M9.3 registran entregas y devoluciones. | Ninguna columna nueva. Separar el cambio del área custodia (Administrador) de la edición operativa del recurso (Supervisor). Comprobar que cada movimiento identifique a quien entrega y a quien recibe o devuelve. |
| Solicitud de reservas | Administrador y Supervisor (`RecursoPolicy::reservar`). | Solo Supervisor autorizado; el Operador sigue sin reservar. |

## 6. Requisitos de migración

- Migraciones nuevas y aditivas; sin editar las históricas de M8/M9 ya ejecutadas en bases persistentes.
- **Designaciones contractuales:** tabla con persona, designación, ámbito, vigencia, motivo, otorgante y
  revocación; auditadas. Comparte el modelo de designaciones de D-04 si se implementan juntas.
- **Proveedores:** columnas nuevas para tipo y homologación (estado, alcance, homologado por, fecha, motivo). Los
  proveedores existentes se migran como **«registrado con reglas anteriores»**, sin presumir homologación; deben
  homologarse antes de formalizar contratos nuevos.
- **Contratos formalizados existentes:** conservan su formalización y autor. Las reglas nuevas aplican a
  formalizaciones posteriores y a adendas.
- **Reservas:** columnas de aprobación (estado, aprobador, fecha, motivo) y de condición de devolución. Las
  reservas existentes no se reevalúan ni se cancelan.
- **Auditor M9 y Administrador:** cambios de Policies y Actions, sin migración de datos.
- Estrategia de `ARQUITECTURA_SIGO.md`: ampliar, poblar con correspondencias revisadas, validar, endurecer. Su
  ejecución sobre datos existentes requiere revisión y autorización separadas. Compatibilidad con SQLite y Percona
  8.4 (comparaciones exactas en CHECK y disparadores).

## 7. Pruebas de aceptación

Cubrir los cuatro roles, usuarios inactivos, designaciones vencidas o revocadas y manipulación de IDs.

**D-06**
1. El Administrador no puede crear, editar, homologar ni formalizar proveedores, contratos ni garantías (pantalla y
   ruta directa), pero sí asignar y revocar designaciones, con auditoría.
2. El Administrador no puede recibir designaciones contractuales.
3. Quien registró un proveedor no puede homologarlo; otro Supervisor con designación vigente sí.
4. Un proveedor homologado para el área A no puede ser parte de un contrato del área B, y su homologación no da
   acceso a expedientes de B.
5. Quien preparó o modificó la versión N no puede formalizarla; un responsable contractual distinto sí.
6. No se formaliza sin documento firmado de la versión actual, partes homologadas, vigencia, cobertura por
   compromisos (con presupuesto) o garantía exigida.
7. Una adenda crea la versión N+1, vuelve a borrador, conserva la versión N y exige nueva formalización
   independiente; si sube el valor sin cobertura, no se formaliza.
8. Los contratos formalizados antes del cambio conservan su estado y autor.
9. Las garantías conservan su historial de versiones y solo las gestionan designaciones autorizadas.

**D-12**
10. Recurso de P con orden de P y recurso sin proceso con orden de su área: reserva ordinaria.
11. Recurso de P con orden de Q (misma área): queda pendiente de aprobación; el solicitante no puede aprobarla;
    un Supervisor con autoridad sobre P sí.
12. Recurso de otra área: solo con autorización excepcional; no concede acceso al área propietaria.
13. Sin aprobador independiente, la reserva queda pendiente y se avisa; nunca se aprueba sola.
14. Reprogramar revalida disponibilidad y aprobación y conserva el historial de fechas.
15. Una devolución vencida genera un único aviso y no renueva la reserva.
16. Devolución dañada, incompleta o pérdida: registra la condición; la disponibilidad cambia solo por decisión
    autorizada; no hay cargos económicos.
17. Concurrencia: dos aprobaciones o reservas simultáneas sobre la misma capacidad no la exceden (SQLite y
    Percona).
18. El Administrador no puede registrar ni editar recursos, reservar, aprobar préstamos, registrar entregas o
    devoluciones ni declarar daños o pérdidas (pantalla y ruta directa), pero sí asignar la custodia y administrar
    catálogos, con auditoría.
19. Asignar la custodia no cambia la disponibilidad ni las reservas vigentes del recurso. Un Operador no puede
    solicitar reservas (pantalla y ruta directa).

**D-02 en M9**
20. El Auditor ve recursos, reservas y movimientos de sus procesos asignados y nada de otros procesos, incluido el
    acceso por URL.
21. En un recurso sin proceso, el Auditor solo ve las reservas y movimientos vinculados a órdenes de sus procesos.
22. Los contadores, búsquedas y exportaciones del Auditor respetan el mismo alcance.

## 8. Pendiente de ratificar

- Designaciones contractuales y su ámbito; requisitos mínimos del expediente de homologación.
- Alcance de la homologación multiárea.
- Aprobador de préstamos y designaciones excepcionales en M9.
- Distribución de funciones de M9 (§3.4) y resoluciones de catálogos, custodia y reservas (§3.5).

**Puntos del registro §7 resueltos o diferidos (A-06, A-10):**

- D-06, «cuenta»: resuelto en §2.4. Se refiere a la **cuenta de acceso** al sistema (RF-105), no a cuentas
  bancarias. *(Corrige la interpretación anterior de este apartado, que la leía como «cuentas de proveedores, p. ej.,
  datos bancarios».)*
- D-06, ejecución mixta por hito: se mantiene lo implementado en M8.3 (§2.5).
- D-12, cuadrillas y kits: diferidos fuera de SIGO 1.1 (§3.2).

**Sigue pendiente:** documentos externos mínimos por tipo de proveedor (D-06).
