# Inventario — etapa 2

Continúa `docs/INVENTARIO_CONSUMO_ETAPA1.md`. Añade almacenes, lotes con vencimiento, traslados entre áreas, conteo
físico con aprobación separada y un informe M11 de movimientos. Migración nueva y aditiva:
`2028_12_07_000001_ampliar_inventario_etapa2`. No cambia el costo promedio ponderado (D-30) ni la custodia del
Supervisor del área (D-31).

## 1. Almacenes

- `almacenes`: código permanente, nombre, área (permanente), ubicación y estado.
- Los gestiona quien custodia el área (`MaterialPolicy::gestionaArea`): un Supervisor del área con
  `recursos.gestionar`.
- Un material pertenece como máximo a un almacén, y debe ser de su misma área. Si el mismo artículo está en dos
  almacenes, se registra un material en cada uno y se mueve entre ellos con traslados.
- No se inactiva un almacén con materiales activos.
- El listado de materiales filtra por almacén.

## 2. Lotes y vencimientos

- `materiales.controla_lotes`. Solo se cambia con existencia cero.
- `lotes_material` guarda la existencia por lote (único por material) con vencimiento opcional. `movimiento_lote`
  reparte cada movimiento entre lotes.
- **Entradas**:
  - Exigen lote, que se guarda en mayúsculas.
  - No se recibe un lote vencido.
  - Un lote existente no cambia de vencimiento.
- **Salidas (FEFO)**:
  - Salen primero del lote que vence antes; los lotes sin vencimiento van al final.
  - El consumo desde una actividad o un mantenimiento no usa lotes vencidos.
  - Los ajustes y los traslados sí pueden sacar lotes vencidos (por ejemplo, para descartarlos).
- **Devoluciones**: vuelven a los lotes consumidos en ese mismo trabajo.
- **Avisos en el listado de materiales**: el filtro «Lotes por vencer (30 días) o vencidos» y el contador de la
  cabecera.

## 3. Traslados

- **Envío**: lo hace quien registra movimientos del material de origen, desde su ficha.
  - La existencia sale en ese momento (movimiento `traslado_salida`) y el traslado queda **en tránsito**.
  - Viaja al costo promedio del origen.
  - Se avisa (`traslado.enviado`) a los Supervisores del área de destino.
- **Recepción**: la hace una persona a cargo del área de destino **distinta de quien envió**.
  - Elige el material de destino: activo, del área de destino, distinto del origen, con la misma unidad, moneda y
    control de lotes.
  - Entra como `traslado_entrada` con los mismos lotes.
- **Cancelación**: la hace quien gestiona el origen mientras el traslado está en tránsito, con motivo. La existencia
  vuelve al origen con sus lotes.

## 4. Conteo físico

- **Apertura**: lo abre quien custodia el área, para toda el área o un almacén.
  - Al abrir se guarda la existencia del sistema de cada material activo («foto»; máximo 500 materiales).
  - Solo puede haber un conteo vigente por área y almacén.
- **Conteo y presentación**: se registran las cantidades contadas (0 está permitido). Solo se presenta con todos los
  materiales contados, y se avisa con `conteo.presentado`.
- **Aprobación**: la hace otra persona a cargo del área, distinta de quien presentó.
  - Cada diferencia contra la foto de apertura se registra como ajuste, enlazado al conteo.
  - Un sobrante en un material con lotes entra a un lote con el código del conteo.
- **Devolver** para recontar, o **anular** sin ajustar, exigen motivo.
- El Operador no ve los conteos.

## 5. Navegación e informe

- Pestañas dentro de inventario: Materiales · Almacenes · Traslados · Conteos físicos. Aplican los mismos permisos que
  sus rutas; el menú principal no cambia.
- Informe M11 **«Movimientos de inventario»** (`inventario`), en PDF y XLSX.
  - Muestra los materiales visibles, filtrados por área, proceso, tipo de movimiento y período.
  - Las cantidades van en celdas numéricas de 3 decimales.
  - Costos e importes solo para Supervisor y Auditor, en la moneda de cada material, sin sumar monedas distintas.

## 6. Auditoría

- Entidades nuevas: `almacen`, `traslado_material` y `conteo_inventario`.
- Los movimientos del material registran también `lotes`, `traslado` y `conteo`.
- No se guardan importes ni motivos en los valores auditados.

## 7. Pruebas

`tests/Feature/Inventario/InventarioEtapa2Test.php`:

- almacenes por área;
- lotes FEFO, vencidos y devolución;
- traslado con recepción ajena y cancelación;
- conteo aprobado por otra persona;
- conteo devuelto y anulado;
- alcance y costos del informe.
