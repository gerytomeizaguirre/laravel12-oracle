# Adquisiciones — etapa 1

Segunda etapa de la propuesta `docs/PROPUESTA_ADQUISICIONES_INVENTARIO_CAMPO.md` (§1). Introduce de forma aditiva el
circuito de compra:

**solicitud → aprobación → orden de compra → recepción → cierre**

Se apoya en el inventario de consumo (`docs/INVENTARIO_CONSUMO_ETAPA1.md`) y en el presupuesto anual por área. No
modifica contratos M8, compromisos, gastos ni pagos M10, ni las órdenes de trabajo.

## 1. Alcance

- **Solicitud de compra** (`solicitudes_compra`, `lineas_solicitud_compra`):
  - Pertenece a un proceso asignado (el área es la del proceso) y lleva una justificación.
  - Tiene de 1 a 20 líneas. Cada línea es un material activo del inventario utilizable en ese área y proceso (toma su unidad), o un bien o servicio libre con descripción y unidad.
  - Estados: enviada, devuelta, aprobada, rechazada, atendida y cancelada.
  - El solicitante puede corregirla (la reenvía) o cancelarla mientras esté enviada o devuelta.
- **Orden de compra** (`ordenes_compra`, `lineas_orden_compra`):
  - Se emite desde una solicitud aprobada, con proveedor homologado para el área y el proceso (`GestionHomologaciones::homologadoPara`), fecha de entrega, condiciones y precio unitario por línea.
  - Las cantidades se copian de la solicitud.
  - Al emitirla, la solicitud pasa a atendida.
  - Estados: emitida, recibida en parte, recibida completa, cerrada por lo recibido y anulada.
- **Recepción** (`recepciones_compra`, `lineas_recepcion_compra`):
  - Es inmutable, por línea, y nunca supera lo pendiente.
  - Si no es conforme, exige observaciones.
  - Las líneas de material registran una **entrada de inventario** (`RegistrarMovimientoMaterial::entrada`) al precio de la orden cuando la moneda coincide con la del material. Si no coincide, la entrada se registra sin costo y se valora al promedio vigente.
- **Cerrar o anular**:
  - Cerrar por lo recibido es posible con recepción parcial.
  - Anular solo es posible sin recepciones, y devuelve la solicitud a aprobada.
  - Ambas exigen motivo.
- **Menú**: «Compras», en *Adquisiciones*, antes de «Contratos».
- **Avisos**:
  - `compra.solicitada` a los Supervisores del área con el proceso.
  - `compra.decidida` al solicitante.
  - `presupuesto.movimiento` por cada movimiento del presupuesto, como hasta ahora.

Fuera de esta etapa:
- cotizaciones y comparación de ofertas;
- adjudicación con umbrales (D-33);
- facturas y pagos de la compra;
- devoluciones al proveedor;
- informes PDF/XLSX.

## 2. Presupuesto (D-29, adoptada provisionalmente)

Las compras de abastecimiento del área se financian con su **asignación del presupuesto anual** del año en curso:

| Acto | Movimiento (`origen = compra`, `orden_compra_id`) | Efecto en el área |
|---|---|---|
| Emitir la orden | Compromiso por el total | Baja el disponible; se rechaza si el total supera el disponible o si no hay presupuesto del año con asignación para el área |
| Recibir | Gasto por lo recibido (cantidad × precio), que liquida el compromiso (`compromiso_origen_id`) | El compromiso pasa a ejecutado. La recepción que completa la orden liquida exactamente el saldo del compromiso, sin diferencias de redondeo por línea |
| Cerrar o anular | **Liberación** del saldo no ejecutado (tipo nuevo `liberacion`) | Vuelve al disponible |

`PresupuestoAnual::balanceArea` y `EstadoCuentaPresupuesto` tratan la liberación como liquidación del compromiso, sin
ejecución. El estado de cuenta del área sigue conciliando (prueba en `AdquisicionesEtapa1Test`).

## 3. Separación de funciones y permisos

| Acto | Quién |
|---|---|
| Solicitar | Operador o Supervisor con el proceso asignado y activo. Un Supervisor, además, en un área que supervisa |
| Aprobar, devolver o rechazar | Supervisor del área con el proceso, **distinto del solicitante** |
| Emitir la orden | Supervisor del área con el proceso, **distinto de quien aprobó** |
| Recibir | Supervisor del área con el proceso, **distinto de quien emitió** |
| Cerrar o anular | Supervisor del área con el proceso |

- **Consulta**:
  - Administrador: todo, sin actuar (B-30) ni ver importes (B-23).
  - Auditor: lo de sus procesos, con importes.
  - Supervisor: lo de sus áreas y procesos.
  - Operador: solo sus solicitudes y las órdenes que las atienden, sin importes.
- **Importes** (`SolicitudCompraPolicy::veCostos`): solo el Supervisor del área con el proceso y el Auditor con el proceso.
- **Validación en servidor**: los IDs de proceso, material, proveedor y línea se validan en el servidor. Un ID ajeno se rechaza.

## 4. Integridad

- **Una transacción por acto**: la fila se bloquea (`lockForUpdate`) y el acto se reautoriza con ella. Los avisos se envían después del commit.
- **Idempotencia**: la solicitud, la orden y la recepción llevan `token_envio`. Un reenvío devuelve lo ya registrado.
- **Concurrencia**: la corrección de la solicitud usa bloqueo optimista (`version`).
- **Auditoría** (`entidad_tipo` `solicitud_compra` y `orden_compra`): guarda códigos, identificadores, estados y versiones. No guarda importes, justificaciones ni motivos.
- **Aritmética exacta**: precios DECIMAL(15,4), importes DECIMAL(15,2) y cantidades DECIMAL(12,3), con brick/math.

## 5. Archivos

- **Migración**: `database/migrations/2028_12_06_000001_crear_adquisiciones.php`.
  - Es nueva y aditiva; añade además `movimientos_presupuesto.orden_compra_id`.
  - No se ha aplicado a ninguna base existente: hacerlo requiere revisión y autorización.
- **Modelos**:
  - `app/Models/SolicitudCompra.php`
  - `app/Models/LineaSolicitudCompra.php`
  - `app/Models/OrdenCompra.php`
  - `app/Models/LineaOrdenCompra.php`
  - `app/Models/RecepcionCompra.php`
  - `app/Models/LineaRecepcionCompra.php`
- **Enums**:
  - `app/Enums/EstadoSolicitudCompra.php`
  - `app/Enums/EstadoOrdenCompra.php`
  - `TipoMovimientoPresupuesto::Liberacion`
- **Políticas**:
  - `app/Policies/SolicitudCompraPolicy.php`
  - `app/Policies/OrdenCompraPolicy.php`
- **Acción**: `app/Actions/Adquisiciones/GestionCompras.php`.
- **Controladores y rutas**:
  - `app/Http/Controllers/Adquisiciones/`
  - `routes/adquisiciones.php`
- **Vistas**:
  - `resources/views/solicitudes-compra/`
  - `resources/views/ordenes-compra/`
- **Pruebas**: `tests/Feature/Adquisiciones/AdquisicionesEtapa1Test.php`. Cubren:
  - flujo completo con recepción parcial y entrada al inventario;
  - balance y conciliación;
  - separación de funciones;
  - devolución, corrección, rechazo y cancelación;
  - IDs y procesos ajenos, proveedor no homologado, precios y fechas inválidos;
  - saldo insuficiente;
  - cierre y anulación con liberación;
  - idempotencia y avisos;
  - Administrador sin importes ni actos.

## 6. Pendiente de ratificar

- **D-29**: si las compras de abastecimiento se financian con la asignación anual del área (adoptado aquí) o con una partida institucional.
- **Segregación**: si debe ser de tres personas distintas (adoptada aquí) o si basta con que el aprobador no sea el solicitante.
- **D-33**: umbrales de cotización y adjudicación (etapa 2).
