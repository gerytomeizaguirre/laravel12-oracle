# Adquisiciones — etapa 2

Continúa `docs/ADQUISICIONES_ETAPA1.md` con cotizaciones, adjudicación con umbral (D-33, provisional), facturas del
proveedor, pagos, lotes en la recepción y un informe M11. Migración nueva y aditiva:
`2028_12_07_000002_ampliar_adquisiciones_etapa2`. No modifica M8 ni M10.

## 1. Cotizaciones

- `cotizaciones_compra` y `lineas_cotizacion_compra`.
- Las registra un Supervisor del área con el proceso mientras la solicitud está **aprobada** (`SolicitudCompraPolicy::cotizar`).
- **Contenido**:
  - proveedor homologado para el área y el proceso;
  - precio unitario por línea;
  - validez (desde hoy y hasta un año);
  - plazo de entrega;
  - observaciones;
  - documento privado opcional (JPG, PNG o PDF de hasta 10 MB).
- Se cotiza en la moneda del presupuesto anual del año, la misma en que se compromete la orden.
- Hay una cotización vigente por proveedor y solicitud. Se **descarta** con motivo y nunca se borra; «vencida» se
  deriva de su validez.
- **Privacidad**: llevan precios, así que solo las ven Supervisor y Auditor (`CotizacionCompraPolicy::view`). El
  Administrador (B-23) y el Operador no las ven.

## 2. Adjudicación (D-33, provisional)

- `config/compras.php`: `umbral_cotizaciones` = 25 000.00 y `minimo_cotizaciones` = 3. Son valores fijos, sin
  variables de entorno, y están pendientes de ratificar.
- **Al emitir la orden** se puede adjudicar una cotización vigente de la solicitud. En ese caso, el proveedor y los
  precios son los de la cotización, no los del formulario.
- **Desde el umbral** (total ≥ umbral):
  - adjudicar a una cotización es obligatorio;
  - la solicitud debe tener al menos el mínimo de cotizaciones vigentes en la moneda del presupuesto.
- **Motivo**: si la cotización elegida no es la de menor total, se exige un motivo (`motivo_adjudicacion`).
- **Orden de comprobación**: primero el presupuesto (asignación y saldo), después D-33.
- La orden guarda `cotizacion_compra_id`. La auditoría registra `cotizacion` y `adjudicacion`, nunca el importe ni el
  texto.

## 3. Facturas

- `facturas_compra`. Las registra un Supervisor del área cuando la orden tiene algo recibido (recibida en parte,
  completa o cerrada), con documento opcional.
- Lo facturado, sin contar las anuladas, **no supera lo recibido**, es decir, el gasto ya registrado en cada recepción.
- La fecha de emisión va desde la emisión de la orden hasta hoy.
- El número es **único por proveedor**, sin distinguir mayúsculas ni espacios (`numero_clave`, restricción en la base).
- Se avisa con `compra.factura` («por pagar») a los otros Supervisores del área con el proceso.
- Se **anula** con motivo solo si no tiene pagos. Su importe vuelve a quedar por facturar.

## 4. Pagos

- `pagos_compra`. Son inmutables, totales o parciales.
- Los registra un Supervisor del área **distinto de quien registró la factura**.
- El importe no supera el saldo de la factura, y la fecha va desde la emisión de la factura hasta hoy.
- Al llegar el saldo a 0, la factura pasa a **pagada**.
- **Pagar no crea un segundo gasto**: el gasto presupuestario se registró al recibir (etapa 1). Ejemplo: gasto 700
  con pagos 400 + 300 da costo 700, saldo 0 y un solo movimiento de gasto.

## 5. Recepción con lotes

- Para los materiales con control de lotes (`docs/INVENTARIO_ETAPA2.md`), cada línea recibida pide lote y vencimiento
  opcional. Los errores se muestran en la línea.
- La tolerancia de recepción sigue en 0: no se recibe más de lo pendiente.

## 6. Informe M11

**«Órdenes de compra»** (`compras`), en PDF y XLSX:

- Incluye las órdenes visibles (`OrdenCompra::visiblePara`) emitidas en el período, filtradas por área, proceso y
  estado.
- Columnas: proveedor, estado y cotización adjudicada.
- Importes (total, recibido, facturado, pagado y por pagar) solo para Supervisor y Auditor.

## 7. Pruebas

`tests/Feature/Adquisiciones/AdquisicionesEtapa2Test.php`:

- cotizaciones, permisos y adjudicación D-33 (umbral, mínimo y motivo);
- cotización opcional bajo el umbral y descarte;
- factura y pagos 400 + 300 sin segundo gasto, y privacidad e informe;
- no se factura sin recepción, y la factura sin pagos se anula;
- recepción con lotes.

`AdquisicionesEtapa1Test` sigue pasando.
