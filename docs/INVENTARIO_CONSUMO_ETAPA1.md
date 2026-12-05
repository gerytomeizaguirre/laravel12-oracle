# Inventario de consumo — etapa 1

Primera etapa de la propuesta `docs/PROPUESTA_ADQUISICIONES_INVENTARIO_CAMPO.md` (§2). Hasta ahora el consumo de
inventario (RF-078) estaba fuera de alcance. Esta etapa lo introduce de forma aditiva. No modifica recursos ni
reservas de M9, ni las órdenes, actividades o mantenimientos existentes.

## 1. Alcance

- **Materiales** (`materiales`): consumibles que se gastan al trabajar, como repuestos, filtros, lubricantes o cable.
  - Código permanente y unidad de medida.
  - Área custodia y proceso opcional.
  - Existencia, mínimo y punto de reorden.
  - Moneda y costo promedio.
  - Se inactivan sin borrarse.
- **Libro de movimientos** (`movimientos_material`): inmutable. No se edita ni se elimina; el modelo lo impide.
  - Tipos: entrada, consumo, devolución de sobrante, ajuste (suma) y ajuste (resta).
  - Cada movimiento guarda la existencia y el costo promedio resultantes. La existencia del material es siempre la suma del libro.
- **Consumo desde el trabajo**: la sección «Materiales usados» de la ficha de una actividad (M5) y de un mantenimiento (M6) permite:
  - registrar consumos;
  - devolver el sobrante;
  - ver lo consumido, lo devuelto y el neto, con el importe para quien puede ver costos.
- **Aviso de reorden**: cuando un movimiento deja la existencia en el punto de reorden o por debajo, se avisa a los Supervisores activos del área custodia (`material.reorden`, aviso interno después del commit).
  - Solo se avisa al cruzar el umbral, no en cada movimiento siguiente.
  - El listado ofrece los filtros «En punto de reorden» y «Bajo el mínimo».
- **Menú**: «Materiales», en *Gestión de inventario*, junto a «Recursos y reservas».

Fuera de esta etapa:
- solicitudes de compra y recepción contra orden de compra (etapa de adquisiciones);
- transferencias entre áreas;
- lotes y vencimientos;
- consumo desde tareas de trabajo (`tareas_trabajo`), porque esos archivos tienen cambios pendientes de las Etapas 1–3;
- informes PDF/XLSX del inventario.

## 2. Decisiones adoptadas provisionalmente (pendientes de ratificar)

| Decisión | Adoptada | Motivo |
|---|---|---|
| **D-30** Valoración | Costo promedio ponderado | Fórmula: `(existencia × promedio + cantidad × costo) / (existencia + cantidad)`, a 4 decimales HALF_UP. Las salidas y devoluciones se valoran al promedio vigente y no lo cambian. Una entrada sin costo se valora al promedio vigente. Es simple, auditable y no exige lotes. |
| **D-31** Custodia | Supervisor del área custodia, con acceso al proceso si el material lo tiene | Es la misma regla que ya gestiona M9 (`RecursoPolicy::gestiona`). El Administrador consulta sin gestionar (B-30), salvo con el ajuste temporal del asesor (`config/revision.php`, `administrador_gestiona_inventario`). |

D-29 (presupuesto de abastecimiento), D-32 y D-33 no se aplican en esta etapa.

## 3. Permisos

| Rol | Consulta | Gestiona (alta, edición, entradas, ajustes, inactivar) | Consume / devuelve | Ve costos |
|---|---|---|---|---|
| Administrador | Todos | No (solo con el ajuste del asesor) | No | **No** (B-23) |
| Supervisor | Sus áreas; con proceso, solo si lo tiene asignado | Sí, en sus áreas | Si gestiona la orden de la actividad o el mantenimiento | Sí, de sus áreas |
| Operador | Materiales de sus procesos; sin proceso, los de su área | No | Si es responsable de la actividad o del mantenimiento | No |
| Auditor | Materiales de sus procesos asignados | No | No | Sí |

- **Consumo y devolución**: se autorizan con la política del trabajo (`ActividadPolicy::agregarSeguimiento` o `MantenimientoPolicy::ejecutar`), con el trabajo abierto.
- **Material válido**: debe estar activo y ser del área del trabajo. Si tiene proceso, debe coincidir con el proceso del trabajo.
- **IDs ajenos**: enviar el ID de un material ajeno se rechaza en el servidor.
- **Límite de devolución**: no se puede devolver más que lo consumido menos lo ya devuelto en ese mismo trabajo.

## 4. Integridad

- **Una sola transacción por movimiento**:
  1. bloqueo de la fila del material (`lockForUpdate`);
  2. comprobación de saldo (nunca queda negativo);
  3. inserción del movimiento;
  4. actualización de la existencia y del promedio;
  5. auditoría.
- **Idempotencia**: los formularios de alta y de movimientos llevan `token_envio` (UUID único). Un reenvío devuelve el registro ya creado en lugar de duplicarlo.
- **Edición del material**: usa bloqueo optimista (`version`). La existencia y el costo nunca se editan a mano.
- **Auditoría** (`entidad_tipo = material`): guarda identificadores, tipo, cantidades y existencias. No guarda costos, motivos ni referencias.
- **Cantidades y costos**: DECIMAL(12,3) y DECIMAL(15,4), con aritmética exacta (`App\Support\Inventario\Cantidades`, brick/math), sin float.

## 5. Archivos

- **Migración**: `database/migrations/2028_12_05_000001_crear_inventario_materiales.php` (nueva y aditiva). No se ha aplicado a ninguna base existente: hacerlo requiere revisión y autorización.
- **Modelos y política**:
  - `app/Models/Material.php`
  - `app/Models/MovimientoMaterial.php`
  - `app/Enums/TipoMovimientoMaterial.php`
  - `app/Policies/MaterialPolicy.php`
- **Acciones y consultas**:
  - `app/Actions/Inventario/GuardarMaterial.php`
  - `app/Actions/Inventario/RegistrarMovimientoMaterial.php`
  - `app/Queries/Inventario/MaterialesDelTrabajo.php`
  - `app/Support/Inventario/Cantidades.php`
- **Controladores y rutas**:
  - `app/Http/Controllers/Inventario/`
  - `routes/inventario.php`
- **Vistas**:
  - `resources/views/materiales/`
  - sección incluida en `actividades/show` y `mantenimientos/show`
- **Pruebas**: `tests/Feature/Inventario/InventarioConsumoEtapa1Test.php`. Cubren:
  - roles permitidos y denegados, áreas cruzadas, manipulación de IDs y cuentas inactivas;
  - saldo insuficiente, devolución mayor que lo usado, trabajo cerrado y material inactivo;
  - cálculo del promedio ponderado;
  - Administrador sin costos y Auditor de solo lectura;
  - aviso de reorden único;
  - idempotencia, inmutabilidad y saldo igual a la suma del libro.
