# Diseño funcional de los pendientes de B-06, B-07 y B-08 (SIGO 1.1, Fase 6)

**Estado:** propuesta revisada el 2026-11-30.
- **Aprobados para la primera ronda:** A-1, D-08, D-14 y D-19, implementados (ver §8). D-08-bis aprobado e implementado en la revisión previa a B-09.
- **Diseño base aceptado:** corrección, anulación y reintegro mediante actos nuevos, sin pagos negativos ni movimientos bancarios automáticos.
- **Resto:** propuesta sujeta a ratificación formal; no constituye regla institucional mientras no se apruebe.

**Base:**
- `docs/DECISIONES_D04_D05_D07.md`: D-05 §3.2–§3.7, §5 y §7.
- `docs/AJUSTES_B05_B08.md`.
- Código de `feature/sigo-11-fase6-integracion` (sin commit), revisado el 2026-11-30.

## 0. Principios comunes propuestos

| Código | Principio |
|---|---|
| **P1** | **Contenido inmutable, estado con transiciones registradas.** Ver la precisión de P1 debajo de esta tabla. |
| **P2** | **Dos personas.** El gestor solicita y otra persona con designación vigente autoriza. Se aplican las incompatibilidades por participación registrada (D5) y el aviso D6 si no hay decisor independiente. El Administrador no decide. |
| **P3** | **SIGO registra, no ejecuta.** SIGO no transfiere, compensa ni reclama dinero. Una devolución se registra solo cuando existe evidencia del ingreso. Ningún acto genera otro acto financiero de forma automática. Se excluyen las cancelaciones de borradores derivadas, que ya existen. |
| **P4** | **Sin importes negativos.** No se crean gastos ni pagos negativos (D-05 §3.4). Los netos se calculan como bruto − anulado − reintegrado. |
| **P5** | **Invalidación de lo pendiente, validez histórica de lo certificado.** Ver la precisión de P5 debajo de esta tabla. |
| **P6** | **Patrón técnico común.** Cada acto lleva token idempotente, revalidación con filas bloqueadas, restricciones en base de datos y evento de auditoría propio. |

### Precisión de P1: inmutabilidad y cambios de estado

La inmutabilidad se aplica al **contenido económico y probatorio** de un registro confirmado:
- importe, moneda, fechas, partes, vínculos (gasto, compromiso, contrato, pago corregido);
- autor original, comprobantes y huella.

Ese contenido nunca cambia, ni con `UPDATE` ni desde la aplicación.

El **estado** de un registro confirmado sí puede cambiar, con estas condiciones:
1. solo por transiciones hacia delante, enumeradas y cerradas;
2. cada transición procede de un acto propio registrado y autorizado, con autor, fecha, motivo, token y evento de auditoría;
3. la base de datos permite únicamente las transiciones previstas, con los datos de su acto, e impide el retorno a estados anteriores y el borrado;
4. el estado nuevo no borra ni reescribe el contenido: queda junto a él y referencia el acto que lo produjo.

Ejemplos:
- `gasto confirmado → anulado` (acto: solicitud de anulación autorizada);
- `pago registrado → anulado` (acto: anulación de pago, B6-1);
- `compromiso activo → liberado/cancelado/cumplido` (acto: solicitud de cierre autorizada o declaración de cumplimiento);
- `cierre confirmado → reabierto` (acto: reapertura autorizada, B8-2).

Lo que P1 prohíbe es corregir **reescribiendo**. Lo que permite es dejar constancia de un hecho posterior **mediante un estado nuevo justificado por un acto separado**.

### Precisión de P5: conciliación pendiente frente a cierre certificado

- **Antes de confirmar:** una solicitud de cierre pendiente es una propuesta sobre una fotografía. Si los datos cambian, su huella deja de coincidir y queda desactualizada; no puede confirmarse.
- **Cierre confirmado:** es una certificación histórica de la fotografía que tenía en ese momento, con su huella. Esa certificación **sigue siendo válida como hecho histórico** aunque después existan reaperturas o ajustes:
  - la huella del cierre no se recalcula ni se sobrescribe;
  - el cierre no pasa a «desactualizado»;
  - los informes muestran siempre lo certificado y la fecha de certificación.
- **Orden no finalizada:** después del cierre no hay movimientos ordinarios (bloqueo vigente). Los datos solo pueden cambiar mediante una reapertura autorizada (B8-2):
  - el cierre pasa a `reabierto` (constancia, no invalidación retroactiva);
  - el requisito M10 vuelve a «Pendiente» hasta un cierre nuevo.

  La comprobación de huella de `ControlFinancieroCierre` es una salvaguarda frente a cambios no autorizados, no un mecanismo de invalidación.
- **Orden finalizada:** los ajustes poscierre (B8-3) **no** reabren la orden, **no** alteran el cierre y **no** revierten la finalización.
  - El requisito M10 solo se evalúa al finalizar; después no se vuelve a exigir.
  - Los ajustes se presentan como «movimientos posteriores al cierre certificado», con netos actualizados en el expediente y en los informes, separados de lo certificado.

## 1. Acuerdos funcionales registrados (pendientes de ratificación formal)

| N.º | Acuerdo | Situación del código |
|---|---|---|
| A-1 | La justificación de «no aplica» es obligatoria. Tras eliminar espacios no puede quedar vacía. Máximo 2,000 caracteres. Sin mínimo de 20. | **Difiere:** hoy `GestionCierreFinanciero::solicitar` exige al menos 20 caracteres y la vista tiene `minlength="20"`. Ajuste trivial para la próxima ronda autorizada (Action, vista y prueba). |
| A-2 | El cierre «no aplica» requiere cierre técnico previo. | Coincide (`exigirCierreTecnico`). |
| A-3 | Un Supervisor que confirmó gastos puede confirmar el cierre si tiene designación válida de conciliador, no solicitó el cierre, no autorizó pagos de la orden y satisface las demás incompatibilidades. | Coincide: no existe exclusión por confirmar gastos. |
| A-4 | Una solicitud presupuestaria pendiente bloquea la confirmación del cierre. | Coincide. |

---

## 2. B-06 — Pagos

### Situación actual común
- **Estados de pago:** `borrador` → `registrado`, o `borrador` → `cancelado`. Solo se cancela un borrador. Un pago registrado es inmutable y no existe ningún acto posterior sobre él.
- **Solicitudes de pago:** `solicitada` → `autorizada`, invalidable mientras el pago sea borrador. La autorización excluye a quien solicita, crea o edita el borrador.
- **Anulación de un gasto confirmado:** `GestionGastos::anular` la hace el gestor, con motivo y sin autorización independiente. Se rechaza si el gasto tiene pagos registrados («pendiente de D-05»). La corrección de un gasto es anulación más un gasto nuevo con `corrige_gasto_id`.

### B6-1. Anulación acreditada de un pago registrado
Caso: el desembolso no ocurrió o se registró por error. Por ejemplo, una transferencia rechazada, un registro duplicado o un pago cargado al gasto equivocado.

- **Decisión pendiente:** si un pago registrado puede dejar de computar como pagado, y con qué circuito.
- **Alternativas:**
  - (a) editar o eliminar el pago. Descartada por P1.
  - (b) un pago negativo de compensación. Descartada por P4.
  - (c) un acto separado «anulación de pago», con su propia solicitud y autorización, que deja el pago original en estado `anulado` y conserva todos sus datos.
- **Recomendación: (c).** Conserva el pago y su comprobante, sigue el circuito de D-05 §3.4 y deja un rastro inequívoco.
- **Responsable:**
  - solicita el gestor económico, con motivo y evidencia (constancia de rechazo o de duplicidad);
  - autoriza el aprobador económico independiente.
- **Separación de funciones:**
  - no autoriza quien solicita la anulación;
  - tampoco quien registró el desembolso original.
  - **Decisión:** ¿se excluye también a quien autorizó el pago original? Recomendación: sí, para que nadie valide la corrección de su propia autorización. D6 cubre la falta de personal.
- **Saldos e historial:**
  - el pagado del gasto baja por el importe anulado y el pendiente de pago sube;
  - el gasto, el compromiso y la disponibilidad no cambian;
  - el pago queda `anulado`, enlazado al acto de anulación;
  - los informes muestran el bruto, lo anulado y el neto.
- **Criterios de aceptación:**
  - sin autorización independiente vigente no hay anulación;
  - el reenvío del mismo token no duplica;
  - una anulación por pago, como máximo;
  - el pago anulado no vuelve a computar;
  - la solicitud de cierre pendiente queda desactualizada;
  - si existe un cierre confirmado, el acto se rechaza (ver B8-2 y B8-3);
  - la base de datos impide anular un pago que no esté registrado.
- **Dependencias:** B8-2 y B8-3 (actos tras el cierre); B6-4.

### B6-2. Corrección de un pago registrado
Caso: el desembolso ocurrió, pero se registraron mal el importe, la fecha, la referencia, el método o el proveedor.

- **Decisión pendiente:** si la corrección de datos se hace sobre el registro o mediante sustitución.
- **Alternativas:**
  - (a) editar los campos no monetarios con auditoría. Rompe P1 sobre un registro confirmado.
  - (b) anulación (B6-1) más un pago sustituto con `corrige_pago_id`, que sigue el circuito completo: solicitud, autorización independiente, evidencia y registro.
  - (c) una «nota de corrección» informativa sin efecto en los saldos.
- **Recomendación: (b) para cualquier dato con efecto económico o probatorio.** Es decir, importe, fecha, proveedor, método y referencia bancaria. Es simétrica con la corrección de gastos que ya existe (`corrige_gasto_id`).
  - Se puede añadir (c) para observaciones sin efecto, si negocio lo pide.
  - **Decisión:** ¿se admite (c)?
- **Responsable y separación:** como B6-1 para la anulación. El pago sustituto sigue las reglas actuales de B-06.
- **Saldos e historial:**
  - el neto del gasto queda con el importe correcto;
  - entre la anulación y el registro del sustituto, el pendiente de pago lo refleja;
  - ambos registros quedan enlazados.
- **Criterios de aceptación:**
  - el sustituto no supera el pendiente del gasto;
  - el enlace es único;
  - el informe muestra la cadena original → sustituto;
  - un sustituto sin anulación previa autorizada se rechaza.
- **Dependencias:** B6-1.

### B6-3. Devolución y reintegro
Caso: el dinero salió y vuelve, total o parcialmente. Por ejemplo, un pago en exceso, un pago duplicado efectuado o bienes devueltos.

- **Decisión pendiente:** cómo se registra el ingreso y qué ocurre con el gasto.
- **Alternativas:**
  - (a) tratarlo como anulación. Pierde el hecho de que el dinero salió.
  - (b) un pago negativo. Descartada por P4.
  - (c) una entidad «reintegro» enlazada al pago, con evidencia del ingreso (constancia bancaria o recibo), que reduce el pagado neto.
- **Recomendación: (c), separando el efecto sobre la obligación.**
  - El reintegro afecta solo a lo pagado.
  - Si además disminuyó la obligación (bienes devueltos), el gasto se corrige por separado con el procedimiento actual (anulación más gasto corregido con confirmación independiente). Eso puede llevar a B7-3.
  - SIGO no calcula ni exige devoluciones automáticamente (P3).
- **Responsable:**
  - registra la solicitud el gestor, solo con la evidencia del ingreso;
  - autoriza el aprobador económico independiente.
  - **Decisión:** ¿aprobador o conciliador? Recomendación: aprobador, por simetría con el pago.
- **Separación de funciones:** no autoriza quien solicita ni quien registró el pago original.
- **Saldos e historial (efecto exacto):**
  - Definiciones por gasto:
    - *pagado bruto* = Σ pagos registrados no anulados;
    - *reintegrado* = Σ reintegros autorizados de esos pagos;
    - *pagado neto* = pagado bruto − reintegrado;
    - *pendiente de pago* = importe del gasto vigente − pagado neto.
  - Invariantes:
    - cada reintegro ≤ neto de su pago;
    - pagado neto ≥ 0;
    - pagado neto ≤ importe del gasto vigente.
  - El reintegro **no modifica** el gasto, el ejecutado del compromiso, el comprometido neto ni la disponibilidad. Solo reduce el pagado neto y, por tanto, aumenta el pendiente de pago en el mismo importe.
  - **Caso 1: la obligación sigue igual** (por ejemplo, pago a una cuenta errónea que el proveedor devuelve). El pendiente de pago aumenta y es correcto: se sigue debiendo y habrá que pagar de nuevo por el circuito ordinario.
  - **Caso 2: la obligación disminuyó** (bienes devueltos o descuento acreditado). El reintegro solo no basta, porque dejaría un pendiente de pago que ya no se debe. Debe registrarse además la corrección del gasto por el importe que sí se debe, con confirmación independiente. Así el pendiente vuelve a ser el real. El compromiso conserva su importe; la diferencia se resuelve con B7-3 o B7-4.
  - **Cadena de corrección (decisión D-28):** cuando un gasto con pagos se corrige, el pendiente se calcula sobre la cadena: importe del último gasto vigente − pagado neto de todos los gastos de la cadena. Los pagos no se trasladan ni se editan; siguen vinculados a su gasto original. Hasta que se apruebe D-28, un gasto con pagado neto mayor que cero no se anula.
  - Se conservan el pago, el reintegro, la evidencia y, en el caso 2, el gasto original anulado y su corrector.
- **Criterios de aceptación:**
  - el reintegro no supera el neto del pago;
  - admite reintegros parciales múltiples hasta el neto;
  - nunca hay gastos ni pagos negativos;
  - la conciliación y los informes distinguen lo pagado, lo reintegrado y el neto;
  - un reintegro sin evidencia del ingreso se rechaza.
- **Dependencias:** B7-3 si la obligación disminuye; B8-3 si la orden está finalizada.

### B6-4. Reversión y conservación del historial (transversal)
- **Decisión pendiente:**
  - nombre y alcance de los estados nuevos (`pago.anulado`, reintegro con su propio estado);
  - columnas de enlace;
  - totales de informe.
- **Recomendación:**
  - no habrá una «reversión» genérica: cada situación es B6-1, B6-2 o B6-3;
  - el gasto con pagos registrados solo puede anularse cuando su pagado neto sea cero (por anulación o reintegro total), salvo que se apruebe la cadena de corrección de D-28;
  - los informes M11 muestran el bruto, lo anulado, lo reintegrado y el neto con sus fechas.
- **Criterios de aceptación:**
  - ningún `UPDATE` cambia el importe, la fecha, el proveedor o el gasto de un pago registrado;
  - un trigger o CHECK impide borrar y reabrir registros;
  - los exportes PDF y XLSX reflejan los netos;
  - ningún acto queda fuera de la auditoría.
- **Hallazgo relacionado con B-05:**
  - hoy el gestor anula un gasto confirmado sin autorización independiente; puede ser quien lo registró;
  - D-05 §3.4 pide el circuito de dos personas para las correcciones de pago, pero no lo dice expresamente para los gastos.
  - **Decisión:** ¿la anulación de un gasto confirmado requiere autorización independiente? Recomendación: sí, por coherencia con P2.

---

## 3. B-07 — Compromisos

### Situación actual común
- **Estados:** `propuesto`, `activo`, `cumplido`, `liberado`, `cancelado`. La migración `2027_11_01_000003` admite `cumplido`, pero ninguna acción lleva a ese estado.
- **Liberar o cancelar** (`CerrarCompromiso`):
  - deja el importe vigente en cero;
  - se rechaza si el compromiso respalda gastos confirmados o si es contractual activo;
  - lo decide el gestor solo, sin autorización independiente.
- **Importes:** solo se guardan `importe_original` (inmutable) e `importe_vigente`. El ejecutado se deriva de los gastos confirmados. No hay un acumulado propio de lo liberado: está en los movimientos.
- **Conciliación:** un compromiso activo o cumplido con remanente sin gasto queda «Pendiente».
- **Disponibilidad:** ya aplica D-05 §3.6.1.

### B7-1. Declaración de cumplimiento (total o parcial)
- **Decisión pendiente:** quién declara el cumplimiento y cuándo.
- **Alternativas:**
  - (a) automático cuando lo ejecutado iguala lo vigente. Descartada: omite la conformidad contractual (§3.3) y la decisión humana.
  - (b) declaración del gestor con autorización independiente.
  - (c) que lo decida solo el conciliador al cerrar.
- **Recomendación: (b).**
  - **Total:** solo cuando ejecutado = vigente y no quedan gastos en borrador del compromiso.
  - **Parcial:** un único acto que libera el saldo no ejecutado (B7-3) y deja el compromiso cumplido por lo ejecutado (ejemplo de §3.2: 100,000 → 70,000 cumplidos más 30,000 liberados).
  - La opción (c) recargaría el cierre y mezclaría funciones.
- **Responsable:** solicita el gestor económico; autoriza el aprobador económico independiente.
- **Separación de funciones:**
  - no autoriza quien solicita;
  - **decisión:** ¿se excluye a quien confirmó los gastos del compromiso? Recomendación: no, por coherencia con A-3. Su acto es otro y ya está separado del registro.
- **Saldos e historial:**
  - **total:** el comprometido neto y la disponibilidad no cambian (§3.6.1);
  - **parcial:** la disponibilidad recupera solo lo liberado;
  - se crea un movimiento `cumplimiento`; el compromiso no admite gastos nuevos (salvo B7-4);
  - el original, lo ejecutado y lo liberado se ven por separado.
- **Criterios de aceptación:**
  - no se cumple con gastos en borrador ni sin la evidencia de B7-2;
  - un contrato sin conformidad (B7-5) se rechaza;
  - el reenvío es idempotente;
  - `cumplido` es terminal salvo B7-4;
  - la solicitud de cierre pendiente queda desactualizada.
- **Dependencias:** B7-2, B7-3, B7-5; B8-5.

### B7-2. Evidencia exigible
- **Decisión pendiente (institucional, D-05 §7):**
  - qué evidencia se exige para declarar el cumplimiento y para liberar;
  - en qué tipos de compromiso sin contrato basta la confirmación independiente del gasto.
- **Alternativas:**
  - (a) un documento obligatorio siempre;
  - (b) sin contrato: los gastos confirmados con su comprobante privado bastan, y el documento es opcional;
  - (c) un catálogo de tipos de compromiso con evidencia por tipo.
- **Recomendación: (b) como regla general, con un documento opcional, y (a) para la liberación.**
  - La liberación es una renuncia a una obligación y no tiene gasto que la respalde: debe adjuntar justificación documental (anulación de orden de compra, comunicación del proveedor u otra).
  - La opción (c) queda diferida hasta que negocio defina los tipos. **SIGO no debe inventar esa clasificación.**
- **Responsable:** aporta la evidencia el gestor; la valida quien autoriza (B7-1 o B7-3).
- **Saldos e historial:** sin efecto económico propio. Se aplican las reglas actuales de archivos privados: JPG, PNG y PDF de hasta 10 MB, pendientes de ratificar.
- **Criterios de aceptación:**
  - una liberación sin documento se rechaza;
  - un cumplimiento sin contrato procede con gastos confirmados que tengan comprobante;
  - las descargas están autorizadas por Policy;
  - el documento no se puede reemplazar después de autorizar el acto.
- **Dependencias:** decisión institucional de §7; B7-5 para los contratos.

### B7-3. Liberación parcial del saldo
- **Decisión pendiente:**
  - si se permite liberar el saldo no ejecutado de un compromiso que ya tiene gastos confirmados;
  - si toda liberación requiere autorización.
- **Alternativas:**
  - (a) mantener el bloqueo actual. El compromiso nunca puede cerrar con un remanente y la conciliación queda pendiente indefinidamente.
  - (b) liberación parcial hasta el saldo no ejecutado, con autorización independiente.
  - (c) liberación parcial decidida por el gestor solo.
- **Recomendación: (b).** D-05 §3.2 exige «justificación y autorización».
  - **Decisión:** ¿se extiende la autorización a las liberaciones y cancelaciones sin gastos que hoy hace el gestor solo? Recomendación: sí. Es un cambio de comportamiento de M10.2 que debe aprobarse expresamente.
- **Responsable:** solicita el gestor, con importe, justificación y documento (B7-2); autoriza el aprobador económico independiente.
- **Separación de funciones:** no autoriza quien solicita.
- **Saldos e historial:**
  - el vigente baja por lo liberado y la disponibilidad sube en la misma cantidad;
  - nunca se libera por debajo de lo ejecutado (gastos confirmados más gastos en borrador del compromiso);
  - movimiento `liberacion` con importe parcial.
  - **Decisión técnica:** ¿se añade una columna `importe_liberado` con CHECK `vigente = original − liberado − reducciones`, o se deriva de los movimientos? Recomendación: una columna con CHECK, para certificarla en Percona.
- **Criterios de aceptación:**
  - liberar más que el saldo no ejecutado se rechaza;
  - una liberación parcial deja el compromiso activo, salvo que se declare cumplido en el mismo acto (B7-1);
  - un compromiso contractual exige B7-5;
  - el informe muestra el original, lo ejecutado, lo liberado y el neto.
- **Dependencias:** B7-1, B7-2, B7-5.

### B7-4. Relación con los gastos confirmados
- **Decisión pendiente:** qué ocurre si se anula o corrige un gasto de un compromiso que ya está cumplido.
- **Alternativas:**
  - (a) devolver el compromiso a `activo`. Altera un estado terminal (P1).
  - (b) mantenerlo cumplido y admitir solo el gasto corrector (`corrige_gasto_id`) dentro del importe del original anulado, más una «liberación complementaria» autorizada si la obligación disminuyó.
  - (c) bloquear toda anulación de gastos de compromisos cumplidos.
- **Recomendación: (b).** Conserva el historial y permite corregir sin reabrir.
- **Responsable y separación:** el gasto corrector sigue B-05. La liberación complementaria sigue B7-3.
- **Saldos e historial:**
  - el remanente aparece de forma transitoria y la conciliación lo marca como pendiente;
  - la disponibilidad recupera solo lo que se libere expresamente.
- **Criterios de aceptación:**
  - un compromiso cumplido rechaza gastos nuevos que no sean correctores;
  - el corrector no supera el original anulado;
  - mientras haya remanente sin resolver, no se puede cerrar.
- **Dependencias:** B6-3 (bienes devueltos); hallazgo de B-05 (anulación independiente).

### B7-5. Compromisos con contrato y conformidad contractual
- **Situación:**
  - los compromisos contractuales activos no se liberan, cancelan ni reducen;
  - existe la conformidad individual de entregables M8 (`ConformidadEntregablesProyecto`) y la recepción técnica M5;
  - las designaciones contractuales (D10) están diferidas a B-09.
- **Decisión pendiente:**
  - qué acredita la conformidad contractual de un compromiso;
  - quién es el «aprobador autorizado» de §3.3;
  - qué acto permite liberar un saldo contractual.
- **Alternativas para la conformidad:**
  - (a) la recepción M8 de los entregables asociados;
  - (b) una conformidad expresa del aprobador económico;
  - (c) una conformidad expresa de la designación contractual de B-09.
- **Alternativas para la liberación:**
  - (a) un acto contractual registrado (modificación, terminación o finiquito del contrato) que fije el importe no exigible;
  - (b) la autorización económica sola.
- **Recomendación:**
  - **Conformidad:** (a) cuando el contrato pertenezca a un proyecto con entregables; (c) en los demás casos, cuando B-09 exista. Mientras tanto, (b) como solución transitoria **solo si negocio la autoriza expresamente**.
  - **Liberación:** (a). La autorización económica sola no extingue una obligación contractual (§3.3).
- **Responsable:**
  - la conformidad: según la alternativa elegida;
  - la liberación: el acto contractual (B-09 o M8) más la autorización económica de B7-3.
- **Separación de funciones:** quien da la conformidad contractual no autoriza la liberación económica del mismo compromiso. **Decisión.**
- **Saldos e historial:** como B7-1 y B7-3, referenciando el acto contractual.
- **Criterios de aceptación:**
  - el cumplido contractual sin conformidad acreditada se rechaza;
  - la liberación contractual sin un acto contractual registrado se rechaza;
  - que el estado administrativo del contrato sea «terminado» no basta (§3.3).
- **Dependencias:** **B-09 (D10)**, M8, B8-5.

---

## 4. B-08 — Conciliación y cierre

### Situación actual común
- **Solicitud de cierre:** `pendiente_autorizacion` → `desactualizado`, `retirado` o `confirmado`. Solo el gestor retira.
- **Cierre confirmado:**
  - es definitivo e inmutable en la base de datos;
  - es único por orden (`cerrada_operacion_id`);
  - bloquea todo movimiento económico.
- **Finalización:** `ControlFinancieroCierre` exige un cierre confirmado con la huella vigente.
- **Bloqueos de la conciliación:**
  - una orden cancelada aparece como «Estado técnico: Bloqueado»;
  - cualquier contrato aparece como «Bloqueado: pendiente de resolución contractual».
- **Cancelación de la orden:**
  - se rechaza si hay compromisos activos o cumplidos;
  - los compromisos propuestos se cancelan junto con la orden.

### B8-1. Devolución o rechazo por el conciliador
- **Decisión pendiente:** si el conciliador puede responder negativamente a una solicitud de cierre.
- **Alternativas:**
  - (a) solo el retiro por el gestor, como hoy;
  - (b) «devolver con observaciones»: la solicitud termina en el estado `devuelto` y el gestor corrige y vuelve a solicitar;
  - (c) un «rechazo» definitivo.
- **Recomendación: (b).** El cierre siempre debe llegar a producirse, así que un rechazo definitivo no aporta nada; la devolución con motivo deja constancia de las observaciones.
- **Responsable:** un conciliador con designación vigente, con la misma elegibilidad que para confirmar.
- **Separación de funciones:** no devuelve quien solicitó ni quien autorizó pagos de la orden. Así una persona incompatible no puede bloquear el cierre.
- **Saldos e historial:**
  - sin efecto económico;
  - la solicitud devuelta queda inmutable, con motivo, autor y fecha;
  - libera `abierta_operacion_id`.
- **Criterios de aceptación:**
  - el motivo es obligatorio (mismo criterio que A-1);
  - la devolución es idempotente;
  - no se devuelve una solicitud desactualizada o confirmada;
  - el gestor puede presentar una solicitud nueva;
  - queda auditada.
- **Dependencias:** ninguna.

### B8-2. Reapertura de un cierre confirmado (orden aún no finalizada)
- **Base:** D-05 §3.7 fija la regla: reapertura motivada que decide un conciliador independiente, conservando el cierre anterior y exigiendo una conciliación nueva. Falta ratificar el mecanismo.
- **Alternativas:**
  - (a) un estado `reabierto` en el cierre (única transición permitida desde `confirmado`), que libera `cerrada_operacion_id` y enlaza el acto de reapertura;
  - (b) dejar el cierre intacto y considerar vigente el último cierre confirmado sin reapertura posterior; exige cambiar la unicidad por orden.
- **Recomendación: (a).**
  - Es explícita y fácil de certificar.
  - La reapertura es una entidad propia (solicitud → autorizada o denegada) con motivo y evidencia.
  - Solo procede mientras la orden no esté finalizada.
- **Responsable:** solicita el gestor; autoriza un conciliador independiente.
- **Separación de funciones:**
  - no autoriza quien solicita;
  - **decisión:** ¿se excluye al conciliador que confirmó el cierre? Recomendación: sí, para que nadie revise su propia certificación.
- **Saldos e historial:**
  - se reactivan los movimientos ordinarios y el requisito M10 vuelve a «Pendiente»;
  - el cierre anterior se conserva como `reabierto`;
  - los informes muestran la certificación original y la reapertura.
- **Criterios de aceptación:**
  - una orden finalizada no se reabre (ir a B8-3);
  - una reapertura sin motivo, o autorizada por una persona incompatible, se rechaza;
  - tras la reapertura se exige una conciliación y un cierre nuevos;
  - la base de datos permite solo `confirmado` → `reabierto`, una única vez por cierre.
- **Dependencias:** B6-1, B6-2, B6-3 y B7-4, que serán los motivos habituales.

### B8-3. Ajustes económicos posteriores (orden finalizada)
- **Base:** D-05 §3.7 establece que la orden no se reabre y que el ajuste se documenta vinculado al expediente, sin alterar el cierre histórico. El mecanismo está pendiente.
- **Alternativas:**
  - (a) prohibir todo acto posterior;
  - (b) un «ajuste poscierre» como envoltorio de los actos B6-1, B6-2, B6-3 y B7-4, con solicitud y autorización propias, que no modifica el cierre confirmado;
  - (c) reabrir la orden. Descartada por §3.7 y §4.
- **Recomendación: (b).**
  - Los actos subyacentes conservan sus reglas.
  - El ajuste añade el vínculo con el cierre certificado, la fecha y el motivo.
  - Los informes separan «certificado al cierre» de «ajustes posteriores».
  - **Decisión:** ¿qué actos se admiten? Recomendación: solo los de B-06 y la corrección de gastos. Nada de compromisos nuevos ni de presupuesto.
- **Responsable:**
  - solicita el gestor;
  - aprueba «otra persona autorizada» (§3.7). **Decisión:** ¿aprobador o conciliador? Recomendación: conciliador independiente, porque afecta a un cierre certificado.
- **Separación de funciones:** no aprueba quien solicita, ni quien registró o autorizó el pago afectado.
- **Saldos e historial:**
  - el cierre conserva su huella original y no se recalcula como incumplido;
  - el expediente muestra los netos actualizados junto a los certificados;
  - **no se alteran silenciosamente los períodos cerrados.**
- **Criterios de aceptación:**
  - la finalización y el cierre no cambian;
  - cada ajuste tiene evidencia y autorización;
  - el informe distingue lo certificado de los ajustes;
  - sin un ajuste aprobado, el acto subyacente se rechaza.
- **Dependencias:** B6-1, B6-2, B6-3; B7-4; informes M11.

### B8-4. Órdenes canceladas
- **Situación:**
  - una orden cancelada no tiene compromisos activos ni cumplidos (la cancelación los exige resueltos);
  - puede conservar un presupuesto aprobado, compromisos cancelados o liberados, gastos anulados y pagos cancelados;
  - **hay que comprobar con datos** si puede quedar algún gasto confirmado sin compromiso o algún pago registrado;
  - hoy la conciliación la bloquea.
- **Decisión pendiente:** si una orden cancelada requiere certificación financiera.
- **Alternativas:**
  - (a) no exige ningún cierre (la cancelación ya es terminal);
  - (b) «cierre de cancelación» confirmado por un conciliador cuando la orden tiene cualquier registro económico;
  - (c) «no aplica» automático. Descartada (§3.6).
- **Recomendación: (b) cuando existan registros económicos; (a) cuando no exista ninguno.**
  - Como la orden cancelada no se finaliza, no hay requisito M5.
  - El cierre de cancelación certifica que no quedan obligaciones ni pagos sin resolver.
  - El cierre técnico se sustituye por la cancelación registrada.
  - **Decisión:** ¿basta (a) para las órdenes sin registros, o se exige también un «no aplica» justificado?
- **Responsable:** solicita el gestor; confirma el conciliador independiente (mismas reglas que B-08).
- **Separación de funciones:** como en el cierre ordinario.
- **Saldos e historial:**
  - sin movimientos nuevos;
  - los gastos confirmados pendientes de pago o los pagos registrados deben resolverse antes (B-06 o pago).
- **Criterios de aceptación:**
  - una orden cancelada con un gasto confirmado sin pagar o sin anular no se cierra;
  - el cierre de cancelación no habilita ninguna finalización;
  - los informes lo identifican como tal.
- **Dependencias:** B-06 (resolución de pagos); D-07 (cancelación).

### B8-5. Conciliación de órdenes con contratos
- **Situación:**
  - toda orden con un contrato vinculado (por proyecto, compromiso o gasto) queda «Bloqueado»;
  - hoy esas órdenes no pueden cerrarse ni finalizarse.
- **Decisión pendiente:** qué acredita que las obligaciones contractuales imputadas a la orden están resueltas.
- **Alternativas:**
  - (a) el estado del contrato. Descartada (§3.3).
  - (b) por contrato: cada compromiso contractual de la orden está cumplido con conformidad (B7-5) o con su saldo liberado por un acto contractual, y los gastos contractuales tienen el pagado neto igual al gasto.
  - (c) una declaración expresa del responsable contractual (B-09) por contrato.
- **Recomendación: (b) como regla, con (c) solo para el contrato del proyecto que no tiene compromiso ni gasto en esta orden.**
  - En ese caso basta una declaración de «sin obligaciones imputables a esta orden», o que el contrato esté cancelado.
  - **Decisión:** ¿se acepta esa declaración y quién la emite?
- **Responsable:** la comprobación la calcula SIGO; las declaraciones, B-09; el cierre, el conciliador.
- **Separación de funciones:** el conciliador no puede ser quien dio la conformidad contractual de los compromisos de la orden. **Decisión.** Recomendación: sí, excluirlo.
- **Saldos e historial:** sin efecto propio; la comprobación «Contratos» pasa a «Correcto» o queda «Pendiente» con su motivo.
- **Criterios de aceptación:**
  - un contrato con un compromiso activo con remanente queda pendiente;
  - un contrato con todos sus compromisos cumplidos con conformidad y sus gastos pagados queda correcto;
  - un contrato sin compromiso en la orden y sin declaración queda pendiente;
  - el cambio de estado del contrato altera la huella.
- **Dependencias:** **B-09**, B7-5, M8.

---

## 5. Matriz consolidada de decisiones pendientes

Marca: «I» = decisión institucional (la toma negocio); «F» = decisión funcional (aprobación del diseño).

| ID | Brecha | Procedimiento | Decisión a aprobar | Recomendación | Responsable (solicita / autoriza) | Separación de funciones | Efecto en saldos | Depende de |
|---|---|---|---|---|---|---|---|---|
| D-01 | B-06 | Anulación de un pago registrado | Acto separado que deja el pago `anulado` (F) | Sí (B6-1 c) | Gestor / aprobador independiente | Excluye al solicitante y a quien registró el pago | Pagado ↓, pendiente de pago ↑ | B8-2, B8-3 |
| D-02 | B-06 | Anulación | ¿Excluir también a quien autorizó el pago original? (F) | Sí | — | — | — | D-01 |
| D-03 | B-06 | Corrección de un pago | Anulación más pago sustituto con `corrige_pago_id` (F) | Sí | Como D-01 más el circuito de pago | Como D-01 | Neto correcto | D-01 |
| D-04 | B-06 | Corrección | ¿Se admiten notas sin efecto económico? (F) | Opcional | Gestor | — | Ninguno | — |
| D-05 | B-06 | Devolución o reintegro | Entidad reintegro con evidencia del ingreso; sin pagos negativos (F) | Sí | Gestor / aprobador independiente | Excluye al solicitante y a quien registró el pago | Pagado neto ↓ | B7-3, B8-3 |
| D-06 | B-06 | Devolución con menor obligación | El gasto se corrige por separado, sin automatismo (F) | Sí | Según B-05 | Según B-05 | Gasto ↓ por la corrección | B7-4 |
| D-07 | B-06 | Historial | No hay reversión genérica; anular un gasto exige pagado neto cero (F) | Sí | — | — | — | D-01, D-05 |
| D-28 | B-06 | Cadena de corrección | ¿Se admite corregir un gasto con pagos, calculando el pendiente sobre la cadena original → corrector? (F) | Sí | Según B-05 | Según B-05 | Pendiente = gasto vigente − neto de la cadena | D-05, D-06 |
| D-08 | B-05 (hallazgo) | Anulación de un gasto confirmado | ¿Requiere autorización independiente? (F) | Sí | Gestor / revisor independiente | Excluye al solicitante | Ninguno nuevo | — |
| D-08-bis | B-05 (revisión) | Anulación de un gasto confirmado | ¿Se excluye a quien confirmó el gasto de autorizar su anulación? (F) | Sí (aprobada) | Gestor / revisor independiente | Excluye además al confirmador original | Ninguno nuevo | D-08 |
| D-09 | B-07 | Cumplimiento | Declaración del gestor con autorización; total o parcial (F) | Sí (B7-1 b) | Gestor / aprobador independiente | Excluye al solicitante | Total: sin cambio; parcial: disponible ↑ por lo liberado | B7-2, B7-5 |
| D-10 | B-07 | Cumplimiento | ¿Excluir a quien confirmó los gastos? (F) | No (coherente con A-3) | — | — | — | D-09 |
| D-11 | B-07 | Evidencia | Sin contrato: gastos confirmados con comprobante; liberación con documento obligatorio (I) | Sí | Gestor aporta / autorizador valida | — | Ninguno | D-05 §7 |
| D-12 | B-07 | Evidencia | Catálogo de tipos de compromiso (I) | Diferir | Negocio | — | — | — |
| D-13 | B-07 | Liberación parcial | Hasta el saldo no ejecutado, con autorización (F) | Sí | Gestor / aprobador independiente | Excluye al solicitante | Vigente ↓, disponible ↑ | D-11 |
| D-14 | B-07 | Liberación | ¿Exigir autorización también en liberaciones y cancelaciones sin gastos? Cambia M10.2 (F) | Sí | Gestor / aprobador | Excluye al solicitante | — | D-13 |
| D-15 | B-07 | Liberación | Columna `importe_liberado` con CHECK, o derivación de movimientos (F, técnica) | Columna con CHECK | — | — | — | D-13 |
| D-16 | B-07 | Gastos de un compromiso cumplido | Sigue cumplido; solo gasto corrector y liberación complementaria (F) | Sí | Según B-05 y D-13 | Según B-05 y D-13 | Remanente transitorio | D-06 |
| D-17 | B-07 | Conformidad contractual | M8 si hay entregables; B-09 en otro caso; transitorio: aprobador económico solo con autorización expresa (I) | Sí | Según la alternativa | Quien da la conformidad no libera | — | **B-09**, M8 |
| D-18 | B-07 | Liberación contractual | Exige un acto contractual registrado más autorización económica (I) | Sí | B-09 o M8 / aprobador | Separación respecto de la conformidad | Vigente ↓, disponible ↑ | **B-09** |
| D-19 | B-08 | Devolución por el conciliador | Estado `devuelto` con motivo; sin rechazo definitivo (F) | Sí | Conciliador | Excluye al solicitante y a los autorizadores de pago | Ninguno | — |
| D-20 | B-08 | Reapertura | Estado `reabierto` más entidad de reapertura; solo con la orden no finalizada (F) | Sí | Gestor / conciliador independiente | Excluye al solicitante | Reactiva movimientos; M10 pendiente | B-06 |
| D-21 | B-08 | Reapertura | ¿Excluir al conciliador que confirmó el cierre? (F) | Sí | — | — | — | D-20 |
| D-22 | B-08 | Ajuste poscierre | Envoltorio de los actos de B-06 y de corrección de gasto; no altera el cierre (F) | Sí | Gestor / ¿conciliador? | Excluye al solicitante y a los participantes del acto | Netos actualizados; cierre intacto | D-01, D-03, D-05 |
| D-23 | B-08 | Ajuste poscierre | ¿Quién es la «otra persona autorizada» de §3.7? (I) | Conciliador independiente | — | — | — | D-22 |
| D-24 | B-08 | Órdenes canceladas | Cierre de cancelación si hay registros económicos (F) | Sí | Gestor / conciliador | Como el cierre | Ninguno | B-06 |
| D-25 | B-08 | Órdenes canceladas | ¿Las órdenes sin registros no exigen nada, o un «no aplica»? (I) | Nada | — | — | — | D-24 |
| D-26 | B-08 | Contratos | Regla por contrato basada en B7-5, B7-3 y el pagado neto (F) | Sí | SIGO calcula / conciliador | Excluye a quien dio la conformidad | Ninguno | **B-09**, D-17 |
| D-27 | B-08 | Contratos | Declaración de «sin obligaciones imputables» para el contrato del proyecto sin uso en la orden; ¿quién la emite? (I) | Sí, por B-09 | B-09 | — | — | **B-09** |

**Orden sugerido para programar tras la aprobación:**
1. Ajuste de A-1, D-19 y D-08 (sin dependencias).
2. D-01 a D-07.
3. D-09, D-11, D-13 a D-16.
4. D-20 a D-25.
5. D-17, D-18, D-26 y D-27, cuando B-09 defina las designaciones contractuales.

---

## 6. Certificaciones en Percona 8.4 (cuando se programe)

Separadas de las pruebas de la Fase 6. Las pruebas en SQLite no las sustituyen.

1. CHECK y triggers de los estados nuevos: `pago.anulado`, reintegro, `devuelto`, `reabierto`, `cumplimiento` y la columna `importe_liberado` con su ecuación.
2. Unicidad de los enlaces (`corrige_pago_id`, una anulación por pago, una reapertura por cierre) frente a inserciones simultáneas.
3. Concurrencia:
   - anulación o reintegro simultáneos con el registro de otro pago del mismo gasto;
   - liberación simultánea con la confirmación de un gasto del mismo compromiso;
   - reapertura simultánea con la finalización de la orden.
4. Orden de bloqueo sin interbloqueos: operación → presupuesto → compromiso → gasto → pago → acto.
5. Migraciones de ampliación sobre datos existentes (incluida la de B-08 ya escrita), con su reversión negada cuando hay datos.
6. Rendimiento de los netos (bruto − anulado − reintegrado) en informes y en la conciliación de órdenes con muchos pagos.

## 7. Pruebas integrales de la Fase 6 (cuando se programe)

Separadas de Percona. Se ejecutan sobre SQLite en memoria y en E2E.

1. Recorridos completos por cada procedimiento:
   - pago → anulación → sustituto;
   - pago → reintegro parcial → gasto corregido → liberación complementaria;
   - compromiso 100,000 → 70,000 cumplidos más 30,000 liberados → cierre;
   - cierre → reapertura → ajuste → cierre nuevo;
   - orden finalizada → ajuste poscierre;
   - orden cancelada → cierre de cancelación;
   - orden con contrato → conformidad → cierre.
2. Para cada acto: los cuatro roles, incompatibilidades, revocación de designaciones, IDs ajenos (IDOR), cuentas inactivas, idempotencia y aviso D6.
3. Huella e invalidación: cada acto desactualiza la solicitud pendiente y afecta al requisito M10 según P5.
4. Informes M11 en PDF y XLSX: netos, distinción entre certificado y ajustes, caracteres españoles y protección frente a fórmulas.
5. Interfaz: teclado, errores asociados a campos, confirmaciones y vista móvil de los formularios nuevos.
6. Regresión completa al final de la ronda.

## 8. Primera ronda de programación (autorizada el 2026-11-30)

Alcance: A-1, D-08, D-14 y D-19. Quedan fuera los procedimientos contractuales D-17, D-18, D-26 y D-27, que esperan a B-09. El resultado y las decisiones derivadas se registran en `docs/AJUSTES_B05_B08.md` §5.

**Estado al consolidar (2026-11-30):**
- Implementados: A-1, D-08, D-08-bis, D-14 (incluida la reducción de compromisos como liberación parcial autorizada) y D-19.
- Dependen de B-09 (designaciones contractuales, D10): D-17, D-18, D-26 y D-27, y la conciliación de órdenes con contrato (B8-5).
- Cadena de corrección y devolución: D-06 → D-28 y D-16. También siguen pendientes:
  - reintegros y anulación de pagos registrados (B6-2, B6-3), sin pagos negativos ni movimientos bancarios automáticos;
  - cumplimiento y liberación parcial con gastos (D-09, D-13);
  - reapertura y ajustes poscierre (B8-2, B8-3);
  - órdenes canceladas (B8-4).
- Certificaciones diferidas: Percona 8.4 (ver `docs/AJUSTES_B05_B08.md` §6) y pruebas integrales de la Fase 6.

## 9. Segunda ronda de programación: B-06 y B-07 (2026-11-30)

Alcance: D-01 a D-07 (pagos) y D-09, D-13 y D-16 (compromisos **sin contrato**), con la adaptación de la conciliación (B-08) a los netos nuevos. No se programaron la reapertura ni los ajustes poscierre (D-20 a D-25) ni los procedimientos contractuales (D-17, D-18, D-26 y D-27).

### 9.1 Procedimientos implementados

**Pagos (B-06)**

| Acto | Quién solicita / autoriza | Excluidos de autorizar | Efecto |
|---|---|---|---|
| Anulación acreditada (D-01, D-02) | Gestor con motivo y evidencia / aprobador con designación ordinaria vigente | Solicitante; quien preparó, editó o registró el pago; quien autorizó su solicitud de pago | `registrado → anulado` (todos los datos se conservan); pagado neto ↓, pendiente ↑; movimiento `anulacion` |
| Pago sustituto (D-03) | Circuito ordinario de pago (borrador, evidencia, solicitud, autorización independiente, registro) | Los de B-05 | Nuevo pago con `corrige_pago_id` → pago anulado del mismo gasto; uno vigente por anulado; límite: pendiente del gasto |
| Reintegro (D-05) | Gestor con importe, fecha, referencia opcional, motivo y evidencia del ingreso / aprobador ordinario | Solicitante; quien preparó, editó o registró el pago | Solo al autorizarse: pagado neto del pago ↓; parciales hasta el neto reintegrable; gasto, compromiso y disponibilidad sin cambios |

- Pagado neto = Σ pagos `registrado` − Σ reintegros autorizados de esos pagos. Los pagos anulados no cuentan y no se restan otra vez. Ningún importe es negativo.
- Un pago con reintegros solicitados o autorizados no se anula: el dinero salió. Hay como máximo una anulación y un reintegro abiertos por pago, y no conviven.
- D-06: el reintegro no corrige el gasto. Si además disminuyó la obligación, el gasto se corrige por separado y sin automatismo.
- D-07: un gasto solo se anula con pagado neto cero, es decir, con sus pagos anulados o reintegrados por completo.
- SIGO no ejecuta transferencias ni operaciones bancarias: registra hechos acreditados.
- Las solicitudes pueden retirarse, y el retiro queda en el historial.
- Aviso D6: si no hay aprobador elegible, se avisa al Administrador.
- La ficha del pago muestra:
  - el desglose bruto / reintegrado / neto;
  - los formularios de corrección;
  - el historial de correcciones, con quién solicitó y quién autorizó;
  - las evidencias descargables;
  - los vínculos entre el pago original y su sustituto.

**Compromisos (B-07)**

| Acto | Reglas | Efecto |
|---|---|---|
| Declaración de cumplimiento (D-09) | Activo, sin contrato. Requiere: ejecutado > 0; ningún gasto en borrador; ninguna anulación de gasto pendiente; todos los gastos con comprobante. El importe liberado se calcula en el servidor y se revalida al autorizar | Si queda saldo no ejecutado: movimiento `reduccion` y, a continuación, `cumplimiento`. El vigente del cumplido es lo ejecutado; disponible ↑ por lo liberado |
| Liberación parcial con gastos (D-13) | Activo, sin contrato. Importe ≤ vigente − confirmados − borradores, con vigente resultante > 0 | `reduccion`; vigente ↓, disponible ↑ |
| Liberación complementaria (D-16) | Cumplido con gasto confirmado y remanente (por ejemplo, tras anular un gasto) | `liberacion_complementaria`; sigue cumplido |
| Liberación total de un cumplido (D-16) | Cumplido sin gastos confirmados ni borradores | `cumplido → liberado`. Se conservan la fecha, el actor y el motivo de la declaración |
| Gasto corrector en un cumplido (D-16) | Corrige un gasto anulado del mismo compromiso; importe ≤ el original y dentro del vigente | Confirmación por el circuito B-05. Un cumplido no admite gastos nuevos |

- Todas las solicitudes siguen el circuito D-14: las autoriza un aprobador ordinario distinto del solicitante. D-10: quien confirmó los gastos sí puede autorizar.
- No hay entrada directa: `AjustarCompromiso::ejecutar` sigue rechazando la reducción.
- Un remanente de un compromiso cumplido nunca se libera automáticamente. La conciliación lo marca como Pendiente con un mensaje específico, lo que impide confirmar el cierre.
- El panel del presupuesto muestra por compromiso:
  - original;
  - vigente;
  - ejecutado;
  - reservado por borradores;
  - remanente liberable;
  - liberado acumulado;
  - el historial de solicitudes con su evidencia.

**Conciliación (B-08)**

La conciliación, el informe económico (vista previa, PDF y XLSX) y el panel M11.1 usan el pagado neto:
- Los reintegros autorizados entran en la huella de la conciliación: una solicitud de cierre pendiente queda desactualizada cuando cambian (P5).
- Un pago reintegrado por completo en un gasto anulado no se cuenta como «pago sin gasto vigente».
- El informe económico separa las columnas «Pagado neto», «Pagos anulados» y «Reintegrado».

Los controles existentes se conservan:
- conciliador independiente;
- devolución D-19;
- cierre confirmado;
- «no aplica»;
- bloqueo poscierre;
- huella e invalidación;
- requisito económico para finalizar.

El cierre no se confirma mientras haya abiertas solicitudes de cualquiera de estos tipos:
- anulación de gasto o de pago;
- reintegro;
- liberación, reducción, cancelación o cumplimiento de compromiso.

Se distinguen tres situaciones:
1. Una conciliación pendiente queda invalidada cuando cambian los datos.
2. Un cierre confirmado se conserva como historia.
3. Después del cierre, las correcciones quedan bloqueadas por `BloquearPresupuesto` hasta que se programen D-20 a D-25.

**Evidencia**
- Archivos privados (PDF, JPG o PNG, hasta 10 MB) en `evidencias_correccion_economica`, uno por acto, inmutables.
- Descarga en `operaciones.presupuesto.evidencias-correccion.download`, con `verDetalleEconomico`. La evidencia se resuelve dentro de la orden, de modo que un ID ajeno responde 404.
- Las respuestas llevan `Cache-Control: private, no-store` y `nosniff`.
- La evidencia de una corrección de pago no puede reutilizar un comprobante de la orden ni la evidencia de otro acto vigente del mismo pago.

### 9.2 Migraciones nuevas (ampliaciones compatibles; no ejecutadas sobre bases persistentes)

- `2028_03_01_000001_habilitar_correcciones_pago_b06.php`:
  - columnas en `pagos`: `corrige_pago_id`, `anulado_por_id`, `anulado_at`;
  - tablas `solicitudes_anulacion_pago`, `reintegros_pago` y `evidencias_correccion_economica`;
  - reglas en la base:
    - estado `anulado` solo con una solicitud autorizada por el mismo actor;
    - independencia del registrador y del autorizador del pago;
    - lo reintegrado nunca supera el importe del pago (al solicitar y al autorizar);
    - sustituto único y válido;
    - historial sin edición ni borrado.
- `2028_03_01_000002_habilitar_cumplimiento_compromisos_b07.php`:
  - tipo de solicitud `cumplimiento` (importe ≥ 0);
  - movimientos `cumplimiento` y `liberacion_complementaria`, con su ecuación en el historial encadenado;
  - transiciones `cumplido → cumplido` con vigente menor y `cumplido → liberado`;
  - los datos de la declaración y el contrato de un cumplido son inmutables.
- Ambas reversiones se niegan si existen datos y proceden vacías; hay pruebas de ello.

### 9.3 Decisiones aplicadas de forma provisional (pendientes de ratificación)

- D-01, D-02, D-03, D-05, D-06 y D-07: según la matriz.
- D-03: límite del sustituto = pendiente del gasto. Un sustituto cancelado libera el vínculo.
- D-05: un reintegro abierto por pago. No se admite anulación con reintegros.
- D-09 (parcial): se implementa como cumplimiento más liberación del no ejecutado en el mismo acto.
- D-10: no se excluye a quien confirmó los gastos.
- **D-11 (institucional): regla de evidencia provisional, pendiente de ratificación.**
  - Evidencia obligatoria:
    - al liberar saldo de un compromiso con gastos (confirmados o en borrador);
    - en el cumplimiento que libera saldo;
    - en cualquier liberación de un cumplido.
  - Evidencia opcional: en la liberación, reducción o cancelación sin gastos y en el cumplimiento sin saldo a liberar.
  - Si aparecen gastos entre la solicitud y la autorización, la autorización exige evidencia.
- D-13: el saldo reservado por borradores tampoco se libera.
- **D-15 (técnica): se aparta de la recomendación de la matriz (columna con CHECK).** El liberado se deriva de los movimientos de reducción, liberación y liberación complementaria. La ecuación queda protegida por el historial encadenado `movimientos_m102_historial`. **Decisión técnica aprobada para la integración B-09:** no se agrega columna `importe_liberado`; se conserva el importe original y se derivan las liberaciones parciales y complementarias de movimientos auditables, sin contarlas dos veces. La integridad, inmutabilidad y concurrencia reales requieren certificación en Percona 8.4.
- D-16: según la matriz.

### 9.4 Pendientes

- **D-04** (notas sin efecto económico): no implementada (opcional).
- **D-12** (catálogo de tipos de compromiso): diferida; decisión institucional.
- **D-28** (corregir un gasto con pagos calculando el pendiente sobre la cadena): no aprobada.
  - Un gasto con pagado neto positivo sigue sin poder anularse.
  - Si el efecto sobre la obligación no puede determinarse, la operación queda pendiente; no se generan saldos ficticios.
- **Dependen de B-09:**
  - D-17, D-18, D-26 y D-27;
  - el cumplimiento y la liberación de compromisos contractuales, que siguen rechazados con un mensaje explícito;
  - la conciliación de órdenes con contrato (B8-5).

### 9.5 Integración pendiente con D-20 a D-25

- **D-20 / D-21 (reapertura):** al reabrir, `BloquearPresupuesto` deberá admitir de nuevo los actos de B-06 y B-07. La huella ya incluye pagos anulados, reintegros y movimientos de compromiso, de modo que una conciliación nueva reflejará los cambios.
- **D-22 / D-23 (ajustes poscierre):**
  - envolverán los mismos actos de `GestionCorreccionesPago`, `GestionCierreCompromiso` y la corrección de gasto, sin modificar el cierre confirmado;
  - quién autoriza (D-23) sigue siendo una decisión institucional;
  - los informes tendrán que distinguir los importes certificados en el cierre de los ajustados después.
- **D-24 / D-25 (órdenes canceladas):** usarán el mismo pagado neto. Una orden cancelada con pagos registrados necesitará anulaciones o reintegros antes de su cierre de cancelación.
- **Integración local con B-09 (resuelta; procedimientos contractuales pendientes):**
  - B-09 aporta designaciones contractuales y modifica `GestionContratos` y sus políticas; la segunda ronda financiera permanece íntegra;
  - se combinaron `RegistrarAuditoria` y `routes/web.php`; `OperacionPolicy` y `DestinatariosAviso` conservaron sus cambios financieros sin solapamiento;
  - las migraciones financieras `2028_03_01_*` preceden a la contractual `2028_03_02_000001`;
  - en el nombre «D-06» hay una colisión entre la matriz de B-06 y la numeración de B-09.

### 9.6 Certificaciones pendientes en Percona 8.4

Se suman a las del §6, sin ejecutar:
1. CHECK y triggers de las dos migraciones nuevas. Incluye:
   - las comparaciones en centavos;
   - `exacto()` sobre los estados;
   - las claves foráneas, que solo se crean en MySQL.
2. Concurrencia:
   - reintegro simultáneo con otro reintegro o con una anulación del mismo pago (`abierto_pago_id` y `abierta_pago_id` únicos);
   - sustituto simultáneo;
   - cumplimiento simultáneo con la confirmación de un gasto del compromiso.
3. Orden de bloqueo: operación → presupuesto → gasto → pagos del gasto → pago → acto, y compromiso → gastos.
4. Reversión de las dos migraciones sobre datos existentes (debe negarse).
5. Rendimiento del pagado neto en informes con muchos pagos y reintegros.

## 10. Consolidación con B-09 (2026-11-30)

- **Commits:** la segunda ronda financiera (§9) y la contratación B-09/D-06 quedaron consolidadas localmente en el commit de código `af7a616`; la documentación va en el commit siguiente.
- **Detalle de la integración:** el respaldo verificado, la explicación de la diferencia de aserciones (1,718/27,347 → 1,726/27,147, sin pérdida de cobertura) y la incidencia de Pint sobre la migración histórica M8.5 están en `docs/AVANCE_B09_D06.md`, «Consolidación local».
- **Decisiones abiertas:**
  - D-17, D-18 y D-20 a D-27;
  - los criterios institucionales de contratación aún no ratificados;
  - D-04, D-12 y D-28 (§9.4).

## 11. Etapa A de la Fase 6: B-08 y procedimientos D-20 a D-25 (2026-11-30)

Programado en `feature/sigo-11-fase6-integracion` sobre `58ac3f3`, sin commit. Que la arquitectura esté implementada no significa que haya ratificación institucional. Los valores que dependen de una decisión pendiente están en `config/decisiones_financieras.php`. Se leen solo mediante `App\Support\Presupuestos\DecisionesFinancieras`, y `null` significa «pendiente», que equivale al comportamiento más protector. Ningún formulario ni usuario puede cambiarlos.

### 11.1 Estado por decisión

| Decisión | Estado | Qué está implementado | Qué la activa o completa |
| --- | --- | --- | --- |
| D-20 Reapertura | Implementada | Acto nuevo `reaperturas_cierre_financiero` vinculado al cierre original. El estado vigente se deriva y nunca se sobrescribe el cierre. | Nada: ya funciona con la separación general de D-21. |
| D-21 Separación | Separación general implementada. Exclusión del confirmador como regla provisional. | Solicitante ≠ decisor, designación vigente de conciliador y revocación o vencimiento revalidados con filas bloqueadas. | `d21_excluir_confirmador`: `true` ratifica la exclusión y `false` la retira. Con `null` se excluye de forma provisional y la interfaz lo indica. |
| D-22 Ajustes poscierre | Mecanismo implementado. **Bloqueado.** | Acto `ajustes_poscierre` que habilita un único acto B-05/B-06 para un registro exacto. | D-23. |
| D-23 Facultad | **Pendiente: bloquea D-22.** | La autorización reutiliza las designaciones y separa al solicitante, a los participantes del registro y a quienes solicitaron o confirmaron el cierre. | `d23_facultad_ajuste_poscierre`: `'conciliador'` (recomendación de la matriz) o `'aprobador'`. Mientras sea `null`, las habilidades responden 403 a todos y la Action lo rechaza. |
| D-24 Cancelada con registros | Implementada | Cierre `tipo = cancelacion`, con habilidades propias (`prepararCierreCancelacion`, `decidirCierreCancelacion`) y conciliador independiente. | Nada. Ver limitaciones en §11.5. |
| D-25 Cancelada sin movimientos | **Solo detección.** | La conciliación la identifica (`data-d25`). Se rechaza tanto el «no aplica» como el cierre de cancelación, con `MOTIVO_D25`. | Una decisión institucional y su programación: hoy no existe ningún valor de configuración que conceda la exención. |

### 11.2 Procedimientos

**Reapertura (D-20/D-21):**
1. Un gestor designado la solicita con motivo y evidencia. Requisitos:
   - la orden no es terminal;
   - el cierre está confirmado y vigente;
   - no hay otra solicitud abierta;
   - la evidencia no repite la de otra reapertura.
2. Mientras está pendiente, el cierre sigue vigente: bloquea movimientos y no acredita la finalización.
3. Un conciliador designado e independiente la autoriza (con confirmación expresa) o la deniega con motivo. Al decidir se revalidan, con la orden y el cierre bloqueados:
   - la huella;
   - la vigencia del cierre;
   - la separación;
   - la designación.
4. Al autorizarse:
   - el cierre original conserva todos sus datos y pierde validez operativa (`reabierto_cierre_id`);
   - el ciclo pasa a N+1;
   - el requisito M10 de la finalización vuelve a «Pendiente»;
   - la orden admite otra vez movimientos y una conciliación nueva.
5. La solicitud puede retirarse mientras no se haya decidido. La traza conserva solicitud, decisión, motivo, evidencia, actores, fechas, cierre original y ciclo.

**Ajustes poscierre (D-22), disponibles solo si D-23 se ratifica:**
1. Con la orden finalizada o cancelada y su cierre vigente, el gestor solicita el ajuste de un acto (`anulacion_pago`, `reintegro_pago` o `anulacion_gasto`) sobre un pago registrado o un gasto confirmado de la orden.
2. Lo autoriza la facultad ratificada. Ese ajuste abre una ventana para un único acto y registro (`abierto_clave`).
3. El acto se tramita por el circuito ordinario de B-05/B-06, con su propia autorización:
   - `BloquearPresupuesto::orden(..., poscierre: [acto, objetivo])`;
   - Gate `actuarPoscierre`;
   - `ajuste_poscierre_id` en el acto.
4. Al autorizarse el acto, el ajuste pasa a «aplicado». No hay una segunda lógica económica ni se modifica el cierre certificado.
5. No se admiten presupuestos ni compromisos ordinarios nuevos tras la finalización.

**Cierre de cancelación (D-24):**
1. En una orden cancelada, la cancelación sustituye la conclusión técnica.
2. Se mantienen las demás comprobaciones:
   - compromisos sin obligaciones;
   - gastos resueltos;
   - pagos y reintegros coherentes;
   - ninguna decisión pendiente.
3. Un conciliador independiente confirma el cierre.
4. El cierre de cancelación no acredita la finalización. Una orden cancelada no puede finalizarse ni reabrirse.

**Informe económico M11 (vista previa, PDF y XLSX):** tres columnas nuevas:
- «Gastado certificado al cierre» y «Pagado neto certificado al cierre», tomadas de la fotografía del cierre vigente;
- «Ajustes posteriores al cierre».

La situación neta actual sigue en «Gastado confirmado» y «Pagado neto».

### 11.3 Migración

`2028_04_01_000001_habilitar_reapertura_poscierre_cancelacion_b08.php` es una ampliación compatible y no se ha ejecutado sobre bases persistentes. Cambios:
- `cierres_financieros.tipo` y `ciclo`, con un único índice `unique(cerrada_operacion_id, ciclo)` que sustituye al anterior;
- tablas `reaperturas_cierre_financiero` y `ajustes_poscierre`;
- `ajuste_poscierre_id` en las solicitudes de anulación de pago y de gasto y en los reintegros;
- dos referencias nuevas en `evidencias_correccion_economica`;
- triggers y CHECK que protegen tipo y ciclo inmutables, alta en el ciclo vigente, transiciones, ausencia de borrado y vínculo exacto entre acto y ajuste.

`down()` se niega a revertir si existen reaperturas, ajustes o cierres que no sean ordinarios o tengan ciclo ≠ 0.

### 11.4 Interfaces para la integración contractual (Codex 2: D-17, D-18, D-26, D-27)

- `BloquearPresupuesto::exigirSinCierreConfirmado()` ahora significa «sin cierre **vigente**». `GestionContratos` y `GestionGarantias` lo siguen llamando sin cambios, y tras una reapertura autorizada vuelven a admitir sus actos.
- La comprobación «Contratos» de la conciliación sigue **Bloqueada**: el cierre financiero de órdenes con contratos no se habilita en esta etapa.
- Si D-26/D-27 necesitan ajustes poscierre contractuales, deberán añadir el acto a `AjustePoscierre::ACTOS`, a `OperacionPolicy::actuarPoscierre()` y al trigger `ajustes_poscierre_alta`.
- `CierreFinanciero::vigenteDe()` y `cicloActual()` son la referencia común para saber si una orden está cerrada.

### 11.5 Limitaciones conocidas

- *(Corregido en §12.4.)* Se había indicado que una orden cancelada podía quedar con pagos en borrador o remanentes sin liberar. La verificación posterior mostró que la cancelación ya se rechaza con pagos registrados, gastos confirmados y compromisos activos o cumplidos: esos casos no se alcanzan.
- Un ajuste autorizado no puede retirarse. Si la orden se cancela con una reapertura pendiente, la reapertura queda «solicitada» y ya no puede autorizarse (el trigger lo impide). Ver §12.4.
- Fuera del alcance de los ajustes poscierre: el pago sustituto y el gasto corrector posteriores al cierre.
- *(Resuelto en §12.3.)* `GestionGastos.php:188` comparaba `Contrato::value('estado')`, casteado a enum, con una cadena.

### 11.6 Certificaciones pendientes en Percona 8.4

1. Triggers y CHECK de la migración nueva: comparaciones `exacto()` sobre estados y claves, varios triggers por tabla y claves foráneas creadas solo en MySQL.
2. Sustitución del índice único con la clave foránea `cerrada_operacion_id` activa (primero el compuesto y después la baja del simple).
3. Concurrencia:
   - dos reaperturas simultáneas del mismo cierre (`abierta_cierre_id` único);
   - autorización de una reapertura simultánea con la confirmación de un cierre nuevo;
   - dos ajustes simultáneos del mismo registro (`abierto_clave` único).
4. Reversión de la migración sobre datos existentes (debe negarse).

## 12. Integración de B-08 con las obligaciones contractuales (2026-11-30)

En `SIGO-fase6` se incorporó la entrega contractual de `SIGO-contratos-cierre` (D-17, D-18, D-26 y D-27; ver `docs/AVANCE_D17_D18_D26_D27.md`) sobre B-08 (§11). Ambas partían de `58ac3f3`. No hubo commit.

Antes de integrar se guardaron respaldos verificados con SHA-256 en `C:\Docker_php8\SIGO-respaldos\integracion-contratos-b08-fase6-20261130-1636`. La integración se ensayó primero en un clon aislado.

### 12.1 Archivos compartidos y orden de migraciones

- `routes/web.php`: se combinó automáticamente; las rutas de B-08 y el `require` de `routes/contratos-obligaciones.php` se conservan.
- `HistorialMovimientosReservaE22Test.php`: único conflicto real, en la lista ordenada de migraciones. Se resolvió por orden cronológico: `2028_03_02_000001` (D-06), `2028_03_03_000001_preparar_actuaciones_contractuales`, `2028_04_01_000001` (B-08).
- Las dos migraciones son independientes: no comparten tablas ni triggers. Las pruebas de reversión de B-06/M10.4 siguen deshaciendo primero B-08.

### 12.2 Consulta contractual desde el módulo financiero (D-26)

La pantalla de conciliación consulta `ObligacionesContractuales::evaluar()` y muestra, por contrato:
- el resultado (`pendiente` o `bloqueado`);
- los motivos;
- un enlace al expediente de obligaciones, visible solo si el usuario puede ver el contrato.

Es **solo informativa**. No cambia `ConciliacionEconomica`, la comprobación «Contratos» (que sigue **Bloqueada**), la huella ni los criterios de cierre o liberación.

| Escenario verificado | Resultado |
| --- | --- |
| Compromisos pendientes | `pendiente`; cierre bloqueado |
| Gastos y pagos, incluso con el pago completo | `pendiente`; un saldo en cero no certifica la extinción |
| Conformidad M8 verificable | Cuenta como evidencia (`decisiones_m8`); el cierre sigue bloqueado |
| Sin obligaciones imputables, con declaración D-27 preparada | El motivo D-27 se conserva; la huella no cambia y no hay exención |
| Evidencia incompleta | Se rechaza un documento comercial; una conformidad preparada no habilita nada |
| Contrato terminado sin acreditar la extinción | Compromiso activo; la liberación se rechaza y el fundamento D-18 preparado pierde vigencia con la versión nueva |
| Orden cancelada con contrato | No es D-25; el cierre de cancelación queda bloqueado por «Contratos» |

Una actuación preparatoria nunca se interpreta como conformidad aprobada, extinción de obligaciones o autorización para liberar saldos. `PrepararActuacionContractual` usa `exigirSinCierreConfirmado()`, que significa «sin cierre vigente» (D-20).

### 12.3 Revisión de `GestionGastos.php:188` (corregida)

`Contrato` castea `estado` a `EstadoContrato`, y `Eloquent\Builder::value()` devuelve el atributo ya casteado. La comparación con `'cancelado'` era siempre falsa. Como un contrato `formalizado` puede pasar a `cancelado` con compromisos activos, un gasto en borrador imputado a ese contrato podía **confirmarse como costo contractual** después de la cancelación. Era un bypass de integridad.

La corrección es mínima: se compara el caso del enum y no se añaden reglas. La prueba `IntegracionContratosCierreFase6Test::test_un_contrato_cancelado_no_respalda_la_confirmacion_de_un_gasto` falla sin la corrección y pasa con ella. El contrato terminado sigue respaldando el costo ya incurrido, como indica el comentario original.

### 12.4 Órdenes canceladas: casos verificados y decisiones pendientes

`CompromisosDeOperacion::verificarCancelacion` ya rechaza cancelar una orden que tenga:
- pagos registrados;
- gastos confirmados;
- compromisos activos o cumplidos.

Lo verifican las pruebas de `OrdenesCanceladasPendientesFase6Test`:
- **Pagos en borrador:** no se alcanza. Requieren un gasto confirmado, que impide la cancelación; el borrador se sigue tramitando en la orden no cancelada.
- **Remanentes pendientes:** no se alcanzan. Requieren un compromiso cumplido, que impide la cancelación.
- **Gasto en borrador sobre un compromiso propuesto:** se alcanza. La cancelación anula el compromiso y el borrador se conserva como historia. No se confirma, la conciliación no lo cuenta como costo y el cierre de cancelación procede. No es un caso sin salida, pero queda un borrador permanente.
- **Reapertura pendiente al cancelar:** se alcanza con una orden conciliada sin movimientos confirmados y su cierre vigente. La reapertura queda «solicitada»:
  - no se autoriza, porque la orden es terminal;
  - el gestor no la retira, porque no tiene facultad en una orden terminal;
  - el cierre ordinario sigue vigente;
  - el cierre de cancelación no procede.

  No se borra nada ni se inventa un procedimiento.

Decisiones institucionales necesarias:
1. **Reapertura pendiente en una orden cancelada:** si la cancelación debe impedirse mientras haya una reapertura abierta, o si la reapertura debe retirarse o declararse sin objeto, y quién lo hace.
2. **Cierre ordinario vigente en una orden cancelada:** si basta como cierre financiero de la orden cancelada o si debe sustituirse por un cierre de cancelación (D-24).
3. **Gastos en borrador al cancelar:** si deben descartarse expresamente antes de cancelar o si pueden conservarse como borradores permanentes.

### 12.5 Bloqueos que se mantienen

- D-23: ajustes poscierre.
- D-25: exención de la orden cancelada sin movimientos.
- D-17, D-18, D-26 y D-27: conformidad, liberación, cierre con contratos y ausencia de obligaciones.
- La comprobación «Contratos» sigue bloqueada, así que no hay cierre financiero de órdenes con contratos.

### 12.6 Certificaciones pendientes en Percona 8.4

Se suman a §9.6 y §11.6:
1. La migración `2028_03_03_000001`: triggers de inmutabilidad, CHECK de tipo e importe, y clave foránea compuesta `(contrato_id, version_contrato)` con `versiones_contrato`.
2. Aplicación y reversión de las migraciones `2028_03_03` y `2028_04_01` en ese orden sobre datos existentes.
3. Concurrencia entre la preparación de una actuación y:
   - la confirmación o reapertura de un cierre;
   - un cambio de versión del contrato.
