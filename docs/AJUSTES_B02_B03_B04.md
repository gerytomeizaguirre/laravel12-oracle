# Ajustes de B-02, B-03 y B-04 (SIGO 1.1)

Estado: **implementación parcial en el worktree `feature/sigo-11-d040507`, sin commit ni despliegue**. Referencia funcional:
`docs/DECISIONES_D04_D05_D07.md` §2.4 (D1–D11, acordadas funcionalmente, pendientes de ratificación formal).
B-02, B-03 y B-04 **no se consideran cerradas** hasta integrarse con B-01 y superar la aceptación.

## 1. Cambios realizados

| Decisión | Cambio |
| --- | --- |
| D3 | Sin `limite_importe` ni `moneda_id` en `designaciones_economicas`; se eliminan el CHECK y los triggers de límite, la validación por importe en `FacultadesEconomicas`, `DecidirAutorizacion`, `TramitarSolicitudPago` y `DestinatariosAviso`, los campos del formulario y la prueba de límites. La migración 000001 no estaba versionada ni aplicada (sin rastro en git ni bases en el worktree). |
| D4 | Designación excepcional ligada a un acto pendiente existente: `acto_tipo` (`solicitud_presupuestaria`, `confirmacion_gasto`, `solicitud_pago`), `acto_id` y, para gastos, `acto_version`. La facultad debe coincidir con el acto (`ActoDesignacion::facultad()`); exige orden no terminal, vencimiento futuro, motivo y Supervisor ajeno al área; rechaza a quien participó en el acto. No crea filas en `proceso_usuario`, no aparece en `finanzasVisiblesPara` y `FacultadesEconomicas::tiene()` (lo que consultan las Policies) la ignora. `tieneParaActo()` la reconoce solo para ese acto. Se agota al decidirse el acto o al sustituirlo (gasto editado, solicitud de pago desactualizada). |
| D5 | `ParticipacionPresupuesto`: participa en una versión quien la creó, la presentó, editó su justificación o agregó, editó o eliminó partidas (bitácora con `version_id`). `DecidirAutorizacion` y los destinatarios de aviso excluyen a todos. En gastos, quien registró o editó cualquier versión del borrador no lo confirma. |
| D6 | `AvisarSinDecisorIndependiente`: si la lista de decisores independientes elegibles queda vacía al presentar un presupuesto, guardar un borrador de gasto o solicitar un pago, el acto queda pendiente y se avisa (después del commit) a los Administradores activos con la orden y sin importes, partidas ni proveedores. Nunca hay autoaprobación. |
| D11 | Cada designación es una fila nueva; revocar fija `activa=0`, `clave_alcance=NULL`, `revocada_at` y `causa_revocacion`, registra evento y bitácora. Un trigger (SQLite) y la lógica de la Action impiden reactivar. `RevocarDesignacionesEconomicas` revoca de forma idempotente por: cuenta desactivada, pérdida del rol, salida del área (ordinarias del área), pérdida del proceso (ordinarias limitadas al proceso o a una orden suya), orden terminal y acto agotado. Ganchos en `AjustarResponsabilidadesDeArea`, `ActualizarArea`, `CambiarAcceso`, `CambiarEstadoOperacion`, `DecidirAutorizacion`, `GestionGastos` y `TramitarSolicitudPago`. Restaurar rol, área, proceso o cuenta no reactiva nada. |
| Convenciones | Form Requests `DesignarEconomicaSolicitud` y `RevocarDesignacionEconomicaSolicitud`; la Action revalida dentro de la transacción con filas bloqueadas. Vigencia retroactiva rechazada salvo un margen técnico de 5 minutos (`MARGEN_INICIO_MINUTOS`). |

No se modificaron `OperacionPolicy`, `aprobadores_area`, el acceso de lectura económica del Administrador ni B-08/B-09/B-13/B-17/B-23.

## 2. Limitaciones conocidas

- **Vencimiento**: se aplica en cada consulta (`vigente_hasta > now()`), sin escritura ni evento de «vencida». El historial
  muestra la fecha de término; si se requiere un evento explícito, hará falta una tarea programada (fuera de alcance).
- **D6 a todos los Administradores activos**: es la única excepción a la regla de M11.2 de no notificar por rol completo, autorizada por §2.4.4.
- **Participación en partidas**: se obtiene de la bitácora porque las partidas no guardan autor. Si en el futuro se archiva
  la bitácora, habrá que persistir el autor en la partida.
- **Excepción y Policy**: el designado excepcional no puede ejercer todavía (la Policy no conoce el acto). Ver §4.

## 3. Dependencias de B-01

1. `OperacionPolicy::verPresupuesto` se usa también en `GastoController`, `PagoController` y `ConciliacionController`.
   D9 exige separar la lectura del presupuesto de la del detalle económico.
2. `decidirPresupuesto`, `confirmarGasto` y `autorizarPago` deben aceptar la excepción del acto concreto (D4).
3. `Operacion::scopeFinanzasVisiblesPara` se modificó aquí (excluye excepcionales); B-01 puede tocar el mismo modelo: revisar al fusionar.
4. Las pruebas `LecturaSupervisorOrdenD9Test` están preparadas y omitidas con el motivo «Pendiente de integrar B-01 (D9/D4)».

## 4. Propuesta para `OperacionPolicy` (aplicada en la Fase 6; ver §6)

- `verPresupuesto(User, Operacion)` (presupuesto, partidas, importes, versiones, estados, aprobaciones, historial y totales):
  Administrador; Auditor por proceso asignado; Supervisor con designación ordinaria vigente (`tiene`);
  **D9**: Supervisor activo con `operaciones.supervisor_id === user.id` y `procesoAlAlcance`;
  **D4**: Supervisor con excepción vigente y no agotada sobre un acto de esa orden.
- `verDetalleEconomico(User, Operacion)` (gastos, pagos, comprobantes, datos bancarios, conciliación): igual que hoy,
  **sin** la vía D9; con la vía D4 solo si el acto es un gasto o un pago de esa orden. Sustituye a `verPresupuesto` en
  `GastoController` (líneas 29, 55, 123), `PagoController` (32, 57, 143) y `ConciliacionController` (28).
- `decidirPresupuesto`, `confirmarGasto`, `autorizarPago`: aceptar `tieneParaActo` cuando la ruta identifica el acto
  (solicitud, gasto con versión o solicitud de pago); mantener las exclusiones actuales.
- La vista de presupuesto debe ocultar a la vía D9 enlaces y bloques de gastos, pagos, contratos y conciliación.
- `finanzasVisiblesPara` no añade la vía D9 ni la D4 (sin listados).

## 5. Certificaciones pendientes en Percona 8.4

Las pruebas usan SQLite en memoria, que no ejecuta `FOR UPDATE` ni CHECK como MySQL. Certificar en Percona:

1. CHECK `design_econ_excepcion` y `design_econ_estado` (inserciones incoherentes rechazadas).
2. Reactivación de una designación revocada: en MySQL no hay trigger; la protección es la Action. Valorar un trigger equivalente o aceptarlo documentado.
3. Dos designaciones simultáneas del mismo alcance: una falla por el índice único de `clave_alcance`.
4. Revocación concurrente con una decisión: la decisión que bloqueó la designación termina primero; la otra espera y revalida.
5. Agotamiento: dos decisores (ordinario y excepcional) sobre el mismo acto; solo una decisión y la excepción queda agotada.
6. Desactivación de cuenta concurrente con una confirmación de gasto o autorización de pago.
7. Orden de bloqueo sin interbloqueos: operación → presupuesto → acto → designaciones (orden por id).
8. Rendimiento de `ParticipacionPresupuesto` (consulta JSON `valores->version_id` en `eventos_auditoria`).

## 6. Integración en la Fase 6 (rama `feature/sigo-11-fase6-integracion`, sin commit)

Integrado sobre `c998dcd` junto con B-01. La integración no implica aceptación funcional definitiva.

- `OperacionPolicy::verPresupuesto` (partidas, versiones, estados, aprobaciones y totales) = `verDetalleEconomico` ∪ Supervisor responsable D9 (cuenta activa, `supervisor_id` y asignación vigente al proceso) ∪ excepción D4 vigente y no agotada sobre un acto de esa orden.
- `OperacionPolicy::verDetalleEconomico` (gastos, pagos, comprobantes, conciliación, compromisos y totales contractuales/de proyecto): Administrador (lectura), Auditor por proceso asignado, Supervisor con designación ordinaria vigente o excepción sobre un gasto o una solicitud de pago de esa orden. La vía D9 no llega aquí. La usan `GastoController`, `PagoController`, `ConciliacionController`, los compromisos de `ContratoController` y los totales de `ProyectoController`; las vistas de la orden y del presupuesto ocultan esos enlaces e importes.
- `decidirPresupuesto`, `confirmarGasto` y `autorizarPago` aceptan la excepción de la orden (`FacultadesEconomicas::tieneExcepcionEnOrden`); las Actions siguen exigiendo el acto exacto (`tieneParaActo`) con filas bloqueadas.
- Nueva `decidirSolicitudPresupuestaria` para la ruta HTTP de decisión y el formulario del panel: conserva la vía ordinaria (`decidirAutorizacion`, aprobador del área) y añade solo al designado excepcional de esa solicitud. No modifica `aprobadores_area`.
- `finanzasVisiblesPara` no incluye las vías D9 ni D4: no hay listados por excepción ni por responsabilidad.
- Las 5 pruebas de `LecturaSupervisorOrdenD9Test` están habilitadas, más 3 de interfaz, IDOR y Auditor. `DesignacionesEconomicasD04Test` sustituye la prueba de «bloqueo hasta B-01» por la decisión real del designado excepcional por HTTP con agotamiento.
- `decidirSolicitudPresupuestaria` fue aprobada funcionalmente por el usuario el 2026-11-30, pendiente de certificaciones técnicas.
- B-05 a B-08: ver `docs/AJUSTES_B05_B08.md`. La declaración «sin incidencias» de D-07 está integrada y pendiente de validación integral.
