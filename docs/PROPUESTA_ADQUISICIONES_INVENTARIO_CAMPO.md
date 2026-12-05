# Propuesta de diseño: adquisiciones, consumo de inventario y equipos de campo

**Estado:** propuesta para revisión del asesor. No hay código, migraciones ni cambios de permisos. Las decisiones
D-29 a D-33 (§6) están **pendientes**.

**Origen:** revisión del asesor sobre la organización de SIGO, que tomó como referencia la estructura funcional de
una plataforma comercial de facility management. Se pidió este orden de módulos: órdenes de trabajo, mantenimiento
preventivo, gestión de activos, gestión de inventario, checklists e inspecciones, gestión de proveedores, gestión de
equipos de campo, adquisiciones, y análisis e informes. El menú ya sigue ese orden (commit `de43de4`). Tres grupos
quedaron con funcionalidad incompleta, y esta propuesta los diseña:

| Grupo del menú | Lo que existe hoy | Lo que falta |
|---|---|---|
| Gestión de inventario | M9: recursos individuales y por cantidad, reservas por periodo y capacidad, entrega y devolución, solicitudes de préstamo. | Registrar qué materiales consume cada orden, el saldo por almacén, los mínimos y la reposición. |
| Gestión de equipos de campo | Vista «¿Qué vas a trabajar hoy?», tareas de trabajo, asignación de ejecutores, calendario y Gantt, QR de activos y recursos, reportes públicos por QR, notificaciones internas e interfaz web adaptable al celular. | Una jornada pensada para el técnico en el celular, cuadrillas, carga de trabajo, registro de tiempo y consumo de materiales desde la tarea. |
| Adquisiciones | M8: proveedores y contratos. M10: compromisos, gastos y pagos con autorización independiente. | Solicitud de compra, cotizaciones y comparación, orden de compra y recepción de lo comprado. |

## 1. Principios que no cambian

- **El dinero no se duplica.** M10 separa lo estimado, aprobado, comprometido, gastado y pagado. Una orden de compra
  **crea o usa un compromiso presupuestario**, su factura se registra como **gasto** de ese compromiso, y el pago sigue
  el flujo actual. Pagar no crea un segundo gasto. Recibir mercadería no es gastar.
- **Cuatro roles fijos.** Administrador, Supervisor, Operador y Auditor. «Comprador», «almacenista» o «jefe de
  cuadrilla» no son roles nuevos: son designaciones o asignaciones con alcance, como las designaciones económicas y
  contractuales que ya existen (D-04, D-06, D-12).
- **Alcance por proceso y área, denegado por defecto.** Se aplican Policies, scopes `visiblePara`, contadores,
  exportaciones y descargas. Conocer el ID de un registro ajeno nunca da acceso.
- **Separación de funciones.** Quien solicita no aprueba. Quien aprueba la adjudicación no recibe la mercadería. Quien
  ajusta un conteo no lo aprueba.
- **El Administrador no ve detalle económico (B-23).** Gestiona catálogos, por ejemplo almacenes y unidades. No ve
  importes de cotizaciones ni de órdenes de compra.
- **La historia es inmutable.** Los movimientos de inventario y los cambios de estado no se editan ni se borran. Un
  error se corrige con un movimiento compensatorio y queda en la auditoría.
- **Migraciones nuevas y aditivas, con `lockForUpdate`.** Los saldos y las cantidades se validan con filas bloqueadas,
  y cada envío lleva un `token_envio` idempotente, igual que en M9 y M10.
- **Archivos privados.** Cotizaciones, facturas y fotos se guardan con las reglas actuales: JPG, PNG y PDF de hasta
  10 MB, con nombre generado y descarga autorizada.

## 2. Inventario: consumo de materiales (ampliación de M9)

### 2.1 Idea central

Hoy un recurso «por cantidad» se **presta y se devuelve**. Falta el material que **se gasta**: repuestos, filtros,
aceite, cable. Se propone distinguir la **modalidad** del recurso y llevar un **libro de movimientos** por almacén.

| Concepto | Propuesta |
|---|---|
| Modalidad del recurso | `retornable` (el comportamiento actual de reservas y préstamos) o `consumible` (nuevo). Los recursos existentes quedan como retornables, sin migrar datos. |
| Almacén | Lugar físico de custodia (`almacenes`), ligado a un área y opcionalmente a un proceso. El Administrador lo da de alta como catálogo. |
| Existencia | Saldo de un consumible en un almacén (`existencias`). Se guarda en una columna que se actualiza en la misma transacción que el movimiento, con la fila bloqueada. |
| Movimiento | Registro inmutable (`movimientos_inventario`) de tipo `entrada_recepcion`, `entrada_ajuste`, `salida_consumo`, `salida_ajuste`, `transferencia_salida`, `transferencia_entrada` o `devolucion_sobrante`. |
| Mínimo y reorden | Por existencia: `stock_minimo` y `punto_reorden`. Al bajar del punto de reorden se avisa al supervisor del área custodia, y con adquisiciones (§4) se sugiere una solicitud de compra. |
| Conteo físico | `conteos_inventario` con líneas «contado contra sistema». La diferencia genera ajustes que debe aprobar un supervisor distinto de quien contó. |

### 2.2 Consumo desde el trabajo

- En la ficha de la **actividad** (M5) o de la **tarea de trabajo** se agrega «Materiales usados». El ejecutor escoge
  un consumible del almacén de su área, o lo escanea por QR, e indica la cantidad. Se crea un movimiento
  `salida_consumo` ligado a la orden y a la actividad.
- No se puede consumir más que el saldo. El consumo de una orden terminada o cerrada se rechaza; se corrige con
  `devolucion_sobrante` mientras la orden esté abierta.
- **Costo interno.** Si se aprueba la valoración (D-30), cada salida lleva su costo unitario y la orden muestra
  «Materiales de almacén», separado del gasto M10. Ese dinero ya se registró como gasto al comprar, así que no se
  vuelve a contar en la conciliación.

### 2.3 Permisos

| Acción | Quién |
|---|---|
| Alta de almacenes y unidades | Administrador (catálogo, sin importes) |
| Entradas, transferencias y conteos | Supervisor del área custodia, o un operador con designación de almacén (D-31) |
| Consumo en una orden | El ejecutor asignado a la actividad o tarea, dentro de su proceso |
| Aprobación de ajustes por conteo | Un supervisor del área distinto de quien contó |
| Consulta | Los cuatro roles dentro de su alcance; el Auditor solo consulta |

## 3. Equipos de campo (ampliación de M5 y de la navegación)

### 3.1 «Mi jornada» en el celular

Es una pantalla web pensada primero para el celular, sobre la vista «¿Qué vas a trabajar hoy?». Sin modo sin
conexión, conforme a D-09.

- Lista del día ordenada por hora y prioridad, con el activo, la ubicación y las instrucciones del catálogo.
- Botones grandes para **Iniciar**, **Pausar** y **Terminar**, que usan las transiciones existentes de actividad y tarea.
- **Escanear QR** con la cámara para abrir el activo y confirmar que se está en el lugar correcto. Si no hay cámara,
  se escribe el código a mano (RF-108).
- **Materiales usados** (§2.2), **fotos y evidencias** (con las reglas actuales de archivos) y **notas**.
- Avisos de tareas nuevas o reasignadas, con las notificaciones internas existentes.

### 3.2 Cuadrillas y carga de trabajo

| Concepto | Propuesta |
|---|---|
| Cuadrilla | `cuadrillas` (código, nombre, área, proceso) y `cuadrilla_usuario` (integrante, líder, vigencia). La administra el supervisor del área. |
| Asignación | Una actividad o tarea se asigna a una persona o a una cuadrilla. Si es a una cuadrilla, el líder la reparte. |
| Ausencias | `ausencias` (vacaciones, incapacidad, capacitación) para no asignar trabajo a quien no está. |
| Carga | En el calendario, horas planificadas contra horas disponibles por técnico y por cuadrilla, con alerta de sobrecarga. |

### 3.3 Registro de tiempo

`registros_tiempo` guarda quién trabajó, en qué actividad o tarea, inicio, fin y pausas. Sirve para:

- las horas-persona por orden y por proyecto;
- el **MTTR** (tiempo medio de reparación) por activo y, junto con los periodos de indisponibilidad que ya existen, el
  **MTBF** (tiempo medio entre fallas);
- un nuevo reporte en M11, en PDF y XLSX.

### 3.4 Lo que queda fuera o depende de una decisión

- **Sin conexión:** fuera de SIGO 1.1 según D-09. Requiere cola, sincronización, conflictos, revalidación de permisos
  y protección de datos en el dispositivo.
- **Mapa:** requiere coordenadas en áreas e infraestructuras y un proveedor de mapas externo, lo que implica
  privacidad y conexión con un servicio de terceros (D-32). La alternativa sin terceros es un **plano esquemático**
  por área.
- **Ubicación en tiempo real del técnico:** no se propone, por privacidad, salvo una decisión expresa.

## 4. Adquisiciones (ampliación de M8 y M10)

### 4.1 Flujo

```
Solicitud de compra ──► Cotizaciones ──► Adjudicación ──► Orden de compra ──► Recepción ──► Factura (gasto M10) ──► Pago (M10)
   (necesidad)          (proveedores)     (aprobación)     (compromiso M10)    (almacén)
```

| Etapa | Qué registra | Estados |
|---|---|---|
| Solicitud de compra | Necesidad con líneas (descripción o recurso consumible, cantidad, unidad, justificación), ligada a una orden de trabajo o a un almacén (D-29). | borrador → enviada → aprobada / devuelta / rechazada → atendida / cancelada |
| Cotización | Propuesta de un proveedor registrado en M8, con precio por línea, moneda, plazo, validez y archivo adjunto. | registrada → vigente / vencida / descartada |
| Adjudicación | Cuadro comparativo de las cotizaciones, proveedor elegido y motivo. Si no se elige la más baja, el motivo es obligatorio. | propuesta → aprobada / devuelta |
| Orden de compra | Proveedor, líneas y precios adjudicados, fecha de entrega y condiciones. Al **emitirla** se crea el **compromiso presupuestario** de M10 con el mismo importe. | borrador → emitida → recibida parcial / recibida → cerrada / anulada |
| Recepción | Cantidades recibidas por línea, con conformidad u observaciones. Si la línea es un consumible, genera la **entrada de inventario** (§2). | registrada → conforme / con diferencias |
| Factura y pago | Se registra como **gasto** del compromiso y se paga con el flujo actual de M10. | Los estados actuales de M10 |

### 4.2 Reglas

- **Umbrales** (D-33): por encima de un monto se exigen al menos *n* cotizaciones, o un contrato de M8 en lugar de una
  orden de compra.
- Anular una orden de compra libera el saldo de su compromiso, con los movimientos de liberación que ya existen. Una
  orden con recepciones no se anula: se cierra por lo recibido.
- No se recibe más de lo pedido salvo tolerancia aprobada, y no se factura más de lo recibido.
- Las cotizaciones son **privadas**: solo las ven quienes tienen facultad económica en el área. El Administrador no
  ve importes (B-23).

### 4.3 Permisos

| Acción | Quién |
|---|---|
| Crear una solicitud de compra | Operador o Supervisor dentro de su proceso |
| Aprobar la solicitud | Supervisor del área, distinto del solicitante |
| Registrar cotizaciones y preparar la adjudicación y la orden de compra | Designado económico **Gestor** del área (D-04) |
| Aprobar la adjudicación y emitir la orden de compra | Designado económico **Aprobador**, distinto del Gestor |
| Registrar la recepción | Supervisor u operador designado del almacén, distinto del Aprobador |
| Consulta | Según su alcance. El Auditor consulta con detalle económico, conforme a la proyección actual |

## 5. Orden recomendado de construcción

| Etapa | Contenido | Tamaño | Depende de |
|---|---|---|---|
| 1 | Inventario consumible: modalidad, almacenes, existencias, movimientos, consumo desde la actividad o tarea, mínimos y avisos | Mediano | D-30, D-31 |
| 2 | Equipos de campo: «Mi jornada», escaneo de QR en la tarea, materiales usados, registro de tiempo, MTTR y MTBF en M11 | Mediano | Etapa 1 (para materiales) |
| 3 | Cuadrillas, ausencias y carga en el calendario | Mediano | Etapa 2 |
| 4 | Adquisiciones: solicitud, cotizaciones, adjudicación, orden de compra con compromiso M10 y recepción con entrada a inventario | Grande | D-29, D-33, Etapa 1 |
| 5 | Conteo físico con ajustes aprobados, sugerencia automática de compra al bajar del punto de reorden y plano esquemático | Mediano | Etapas 1 y 4, D-32 |

Cada etapa se entrega con migraciones aditivas, Form Requests, Policies, acciones transaccionales, auditoría,
notificaciones después del commit, vistas con estados vacíos y pruebas.

**Menú resultante:**

- **Gestión de inventario:** Recursos y reservas, Existencias, Movimientos.
- **Gestión de equipos de campo:** Mi jornada, Tareas, Cuadrillas, Calendario.
- **Adquisiciones:** Solicitudes de compra, Órdenes de compra, Recepciones, Contratos, Presupuestos.

## 6. Decisiones que se piden al asesor o a la institución

| Id | Pregunta | Recomendación |
|---|---|---|
| D-29 | ¿Se puede comprar para almacén sin una orden de trabajo? Hoy el compromiso de M10 exige una orden con presupuesto. | Sí, mediante un **presupuesto de abastecimiento por área**, financiado con la asignación anual del área (`asignaciones_presupuesto_area`). Requiere ampliar M10. |
| D-30 | ¿Se valora el inventario? ¿Con qué método? | Sí, con **costo promedio ponderado** por almacén. Es simple, auditable y no exige seguir lotes. |
| D-31 | ¿Quién custodia el almacén? | Una **designación de almacén** por área (como las económicas), sin rol nuevo. Si no hay designado, el supervisor del área. |
| D-32 | ¿Se usa un mapa con un proveedor externo? | No en SIGO 1.1: un plano esquemático por área. Se reevalúa con criterios de privacidad. |
| D-33 | ¿Qué umbrales de monto exigen cotizaciones múltiples o un contrato? | Que los fije la institución por moneda. SIGO los guarda como configuración versionada, sin valores inventados. |

## 7. Pruebas mínimas por etapa

- Los cuatro roles con acceso permitido y denegado, cruces entre áreas, manipulación de IDs y usuarios inactivos.
- **Inventario:** consumo mayor que el saldo; dos consumos simultáneos sobre el último saldo, donde solo uno debe
  pasar; consumo en una orden cerrada; ajuste aprobado por la misma persona que contó (rechazado); suma de movimientos
  igual al saldo.
- **Campo:** iniciar o terminar una tarea ajena; un QR de un activo fuera de alcance, con respuesta indistinguible;
  registros de tiempo que se solapan; cálculo de MTTR y MTBF con datos conocidos.
- **Adquisiciones:** orden de compra emitida que crea exactamente un compromiso; anulación que lo libera; recepción
  mayor que lo pedido; factura mayor que lo recibido; caso de referencia de 700 en gasto con pagos de 400 y 300 (costo
  700, saldo 0); el Administrador sin importes en vistas, exportaciones y bitácora.
- **M11:** reportes nuevos en PDF y XLSX reales, con los mismos filtros y permisos que la consulta.
