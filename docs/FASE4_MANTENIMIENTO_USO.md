# SIGO 1.1 · Fase 4 — Mantenimiento por uso, lecturas y alertas de condición (B-10)

Rama `feature/sigo-11-fase4-mantenimiento` (worktree independiente, base `4522cbb`). Implementa D-03 (lecturas) y D-08 (mantenimiento por uso y condición) sin tocar finanzas, contratos ni otras brechas. Sin commits, merges, push ni despliegues.

## 1. Modelo de datos

Migración única `2027_12_01_000001_crear_medicion_y_uso_d03_d08.php`, aditiva. Su `down()` se niega si existen medidores, lecturas, ciclos, alertas, ocurrencias por uso o variables propias del Administrador. Sin ese historial restaura la UNIQUE (plan, fecha) antes de retirar la de hito y después elimina columnas y tablas; así lo exigen las pruebas con `DatabaseMigrations`. Aplicarla sobre datos existentes requiere autorización separada.

| Tabla / columna | Propósito |
|---|---|
| `variables_medicion` | Catálogo de variables y unidades que gestiona el Administrador. Siembra `horas_funcionamiento` (h, uso acumulado), `kilometraje` (km, uso acumulado), `temperatura` (°C), `presion` (kPa) y `vibracion` (mm/s RMS); estas tres últimas son de condición. El código es permanente. Una variable en uso no cambia de unidad ni de tipo. |
| `medidores` | Uno vigente por activo y variable. Columnas: `instalado_at`, `base_valor`/`base_acumulado` (continuidad tras sustitución), `reemplaza_medidor_id` único y umbrales mínimo/máximo (solo en condición). |
| `lecturas_medidor` | Inmutables. Columnas: `valor`, `valor_equivalente` (uso continuo), `medido_at`/`registrado_at`, `origen`, `estado`, `motivos_revision`, revisión con motivo, `corrige_lectura_id` único, `token_envio` único con huella (idempotencia) y `efectos_at`. |
| `ciclos_mantenimiento` | Ciclos de un plan por uso. Columnas: referencia aprobada, `fecha_base`, origen (`lectura_inicial` o `intervencion`) y estado. `abierto_plan_id` único garantiza a lo sumo un ciclo no cerrado por plan. |
| `planes_mantenimiento.medidor_id` | Medidor del activo que alimenta el plan. |
| `ocurrencias_mantenimiento` | Nuevas columnas `criterio`, `clave_hito` (NOT NULL, rellenada con `tiempo:YYYY-MM-DD`), `ciclo_mantenimiento_id`, `hito`, `criterio_alcanzado`, `umbral_uso` y `lectura_medidor_id`. La unicidad pasa de (plan, fecha) a (plan, clave_hito); la fecha conserva un índice no único. |
| `alertas_condicion`, `seguimientos_alerta_condicion` | Alertas internas deduplicadas: `abierta_clave` único por medidor y condición mientras la alerta está abierta. Las notas de seguimiento son solo de adición. |

## 2. Reglas D-03 / D-08 aplicadas

**Medidores**
- Cada activo tiene solo los medidores que se le registren; no se presume ninguno.
- Altas, edición, retiro y sustitución: Supervisor del proceso, es decir, Supervisor con el proceso asignado que además supervisa su área.
- Retirar conserva las lecturas y se impide si un plan activo usa el medidor.

**Lectura inicial**
- La aprueba el Supervisor del proceso como referencia del ciclo 1. El Administrador no la aprueba.
- Nunca se presume cero. Un plan sin referencia aprobada no se activa ni genera trabajo (`VigenciaPlan::impedimentosUso`).

**Modalidades**
- *Tiempo*: sin cambios funcionales. La unicidad pasa a `tiempo:fecha`.
- *Uso*: el hito k se alcanza con referencia + k·N sobre el `valor_equivalente` de la última lectura válida. Clave `uso:c{ciclo}:h{k}`.
- *Lo que ocurra primero*: un único hito `ciclo:c{n}:h{k}` por cualquiera de los dos criterios. Por tiempo cuenta `fecha_base` + (k−1)·T dentro de la ventana de anticipación; por uso, referencia + k·N. El segundo criterio encuentra la clave ocupada y no duplica la orden.
- *Independientes*: la serie por fechas sigue como hasta ahora y los hitos de uso corren aparte.

**Renovación del ciclo**
- La recepción técnica Conforme de la orden cierra el ciclo y abre el siguiente, en la misma transacción que la decisión.
- La referencia del nuevo ciclo es la lectura registrada con la intervención.
- Si esa lectura no es válida, el ciclo queda `pendiente_referencia` sin generar trabajo y se abre al validarla.
- Registrar la intervención o crear la orden no reinicia nada.

**Sin duplicados ni retroactividad**
- Las claves son únicas y la inserción es condicional.
- Si una lectura supera varios hitos, los intermedios quedan `vencida` sin orden y solo se genera el actual.
- Reintentar efectos o ejecutar el programador es idempotente.

**Lecturas**
- Coherencia cronológica: se rechaza un valor menor al anterior en un acumulado, una medición futura o anterior a la instalación, y el formato no decimal.
- Pasan a *en revisión* el atraso mayor de 72 h (`config('mantenimiento.lecturas.horas_revision')`) y el ritmo imposible (más horas que el tiempo real transcurrido).
- Las lecturas pendientes no producen efectos: ni hitos, ni referencia, ni alertas.
- La revisión la hace otro Supervisor del proceso; no hay autoaprobación. Se decide una sola vez y con motivo.
- La corrección crea una lectura nueva enlazada, marca la original como *corregida* y queda auditada. Las lecturas de referencia de un ciclo no se corrigen.
  - **CR-1 implementado (D4-6):**
    - Una lectura en revisión no se corrige: la valida, rechaza o **devuelve para corrección** un Supervisor del proceso distinto de quien la registró y, si es una corrección, también distinto del autor de la lectura corregida.
    - La devolución deja la lectura en estado `devuelta`: sin efectos, con revisor, fecha y motivo, auditada (`lectura_medidor.devuelta`) y con aviso interno al autor (`lectura.devuelta`).
    - La lectura devuelta la corrigen su autor, si conserva la facultad de registrar lecturas del activo, o un Supervisor del proceso.
    - La corrección queda vinculada (`corrige_lectura_id`), guarda su motivo en `motivo_correccion` y no altera la decisión de revisión de la original.
    - Si la original exigía revisión independiente (devuelta, o con motivos de revisión aunque después se validara), la corrección nace `en_revision` con `revision_heredada` y, si correspondía, `atraso`, aunque cambie la fecha.
    - Una lectura rechazada es terminal: no se corrige; se registra una lectura nueva con los controles normales.
- Estados: válida, en revisión, devuelta para corrección, rechazada y corregida.
- Registro de lecturas: Supervisor del proceso, y el Operador con una orden vigente sobre el activo. No registran el Administrador ni el Auditor.

**Sustitución o reinicio del medidor**
- Lectura final del medidor anterior, lectura inicial del nuevo y `base_acumulado`, de modo que el uso equivalente continúa sin saltos.
- Los planes y el ciclo vigente pasan al medidor nuevo en la misma transacción.

**Condición**
- Temperatura, presión y vibración son informativas, con umbrales por medidor.
- Una alerta abierta por medidor y condición acumula las lecturas fuera de rango.
- Aviso interno a los Supervisores del proceso después del commit. No hay notificaciones externas.
- No crea órdenes ni tickets ni cambia el estado técnico.
- Decisión humana: descartar con motivo, o vincular un ticket u orden existente del mismo activo. Se validan los IDs y se deniegan los ajenos.
- Las notas de seguimiento las añaden el Supervisor del proceso y el Operador asignado al proceso. El Auditor solo consulta; el Administrador no anota.

**Auditoría**
- `RegistrarAuditoria::registrarMedicion` usa listas permitidas.
- Cubre las transiciones de ciclo y referencia del plan.

## 3. Pantallas

- `/activos/{activo}/medicion`: medidores, últimas lecturas y alta de medidor. Enlace «Medidores y lecturas» desde la ficha del activo.
- `/medidores/{medidor}/editar`: datos, umbrales, retiro y sustitución.
- `/medidores/{medidor}/lecturas/nueva` y `/lecturas/{lectura}`: registro, detalle, revisión y corrección.
- `/lecturas/revision`: bandeja «Lecturas por revisar» (menú).
- `/alertas-condicion` y su detalle: seguimiento y decisión (menú «Alertas de condición»).
- `/variables-medicion`: catálogo para el Administrador (menú «Variables de medición»).
- Ficha del plan: sección «Programación por uso» con medidor, ciclo vigente, próximo hito, aprobación de referencia e historial de ciclos.
- Formulario de intervención: lectura obligatoria del medidor cuando la orden procede de un plan por uso.
- Formulario de plan: selector de medidor. Las unidades del catálogo M4 y del plan salen de `variables_medicion`.

## 4. Decisiones funcionales

Estado documental de cierre: **decisiones acordadas funcionalmente, pendientes de ratificación formal.** Ninguna decisión de esta sección modificó código, migraciones ni pruebas.

| N.º | Decisión | Estado |
|---|---|---|
| D4-1 | «Intervención conforme» es la **recepción técnica Conforme** de la orden. La intervención registrada por sí sola no renueva el ciclo. | Acordada funcionalmente, pendiente de ratificación formal |
| D4-2 | El Supervisor del proceso puede registrar y aprobar como referencia la misma lectura inicial, **siempre que** eso no permita omitir la revisión independiente de las lecturas con más de 72 h de atraso. | Acordada funcionalmente, pendiente de ratificación formal |
| D4-3 | Los hitos superados quedan `vencida` sin orden y no bloquean los posteriores, **siempre que** conserven trazabilidad, sigan visibles como vencidos y no oculten incumplimientos ni bloqueen nuevos vencimientos válidos. | Acordada funcionalmente, pendiente de ratificación formal |
| D4-4 | La base de tiempo tras una intervención en días 29–31 usa `addMonthsNoOverflow`. | Acordada funcionalmente, pendiente de ratificación formal |
| D4-5 | Matriz de permisos de la sección 5, con las precisiones P-1 y P-2. | Acordada funcionalmente, pendiente de ratificación formal |
| D4-6 (I-4) | El autor de una lectura pendiente de revisión independiente **no** puede corregirla directamente para retirarla de la bandeja. Ver el detalle debajo de esta tabla. | Acordada funcionalmente, pendiente de ratificación formal. **CR-1 implementado y probado en SQLite** (sección 2) |

**Detalle de D4-6 (I-4).**
- Un Supervisor distinto revisa la lectura y, si corresponde, la devuelve o la rechaza para corrección.
- El registro original y su trazabilidad se conservan.
- Toda corrección vinculada a una lectura que requería revisión independiente conserva esa obligación, aunque cambie la fecha de registro o medición.

**Verificación en el código de las condiciones de D4-2 y D4-3**

D4-2:
- `AprobarReferenciaUso` solo admite lecturas `valida`.
- Una lectura con atraso nace `en_revision` y solo la valida un Supervisor del proceso distinto de quien la registró (`LecturaMedidorPolicy::revisar`).
- La sustitución exige una lectura final válida.
- La corrección directa de una lectura en revisión está denegada y las correcciones heredan la obligación de revisión (CR-1).

D4-3:
- Las ocurrencias `vencida` se guardan con motivo `superado`, clave, ciclo, hito y umbral, y quedan auditadas (`plan_mantenimiento.ocurrencia_vencida`).
- Son visibles en el listado del plan, en su aviso de vencidas y en los conteos de panel y listados.
- Solo dejan de contar como pendientes al omitirse con motivo, y esa omisión queda auditada.
- No bloquean hitos posteriores.
- Falta mostrar ciclo, hito y umbral en el listado (UI-1).

## 5. Matriz de permisos (D4-5)

Todas las condiciones se evalúan en el servidor y con la cuenta activa.

**Criterios**
- **V — Visibilidad del activo** (`Activo::visiblePara`): requiere el permiso `activos.consultar`, que tienen los cuatro roles. El Administrador ve todos los procesos; los demás roles, solo los procesos con asignación explícita vigente en `proceso_usuario`. El área o el ser responsable no conceden acceso.
- **SP — Supervisor del proceso** (`FacultadesMedicion::supervisorDelProceso`): rol Supervisor, asignación vigente al proceso del activo, proceso con área y que el usuario supervise esa área.
- **OV — Operador con orden vigente:** rol Operador, asignación vigente al proceso del activo y responsable de una actividad abierta de una orden vigente cuyo `activo_id` es ese activo.
- **OP — Operador del proceso:** rol Operador con asignación vigente al proceso del activo.

**Precisiones acordadas**
- **P-1 (Administrador):** da de alta, edita y retira medidores. No los sustituye, no registra lecturas operativas, no las revisa ni aprueba referencias.
- **P-2 (Operador):** registra seguimiento informativo de alertas con asignación vigente al proceso (OP). Para lecturas manuales necesita OV. El seguimiento no concede autoridad para resolver la alerta ni para modificar el estado técnico del activo.

Leyenda: ✔ permitido · ✖ denegado.

| Acción | Administrador | Supervisor | Operador | Auditor | Condiciones adicionales |
|---|---|---|---|---|---|
| Ver medición del activo, ficha de medidor y detalle de lecturas | ✔ todos | ✔ si V | ✔ si V | ✔ si V | — |
| Alta de medidor | ✔ | ✔ si SP | ✖ | ✖ | Activo habilitado; un medidor vigente por activo y variable |
| Editar nombre y umbrales | ✔ | ✔ si SP | ✖ | ✖ | Umbrales solo en variables de condición |
| Retirar medidor | ✔ | ✔ si SP | ✖ | ✖ | Se niega si un plan activo lo usa; conserva lecturas |
| Sustituir o reiniciar medidor | ✖ | ✔ si SP | ✖ | ✖ | Medidor vigente de uso acumulado; lectura final válida |
| Registrar lectura manual | ✖ | ✔ si SP | ✔ si OV | ✖ | Medidor vigente; control de coherencia y atraso |
| Lectura con la intervención | según M6.3 | según M6.3 | según M6.3 | ✖ | La autoriza el registro de la intervención; obligatoria en órdenes de planes por uso |
| Ver bandeja «Lecturas por revisar» | ✖ | ✔ con áreas a cargo | ✖ | ✖ | Solo lecturas de procesos donde es SP |
| Validar, rechazar o devolver lectura en revisión | ✖ | ✔ si SP, no la registró y no es autor de la lectura que corrige | ✖ | ✖ | Una sola decisión, con motivo |
| Corregir lectura válida | ✖ | ✔ si SP | ✖ | ✖ | No referenciada por ciclo, ocurrencia o alerta; hereda la revisión si la original la exigía |
| Corregir lectura devuelta | ✖ | ✔ si SP o si es el autor | ✔ si es el autor y OV | ✖ | La corrección nace en revisión (CR-1) |
| Corregir lectura en revisión o rechazada | ✖ | ✖ | ✖ | ✖ | En revisión: primero se revisa. Rechazada: lectura nueva |
| Aprobar referencia de uso (inicial o pendiente) | ✖ | ✔ si SP del proceso del plan | ✖ | ✖ | Lectura `valida` del medidor del plan |
| Ver listado y detalle de alertas | ✔ todos | ✔ si V | ✔ si V | ✔ si V | Listado filtrado por activos visibles |
| Anotar seguimiento de alerta (informativo) | ✖ | ✔ si SP | ✔ si OP | ✖ | No resuelve la alerta ni cambia el estado técnico (P-2) |
| Decidir alerta (descartar o vincular) | ✖ | ✔ si SP | ✖ | ✖ | Alerta abierta; ticket u orden del mismo activo |
| Recibir aviso interno (lectura en revisión, alerta) | ✖ | ✔ si SP | ✖ | ✖ | Excluye al actor |
| Catálogo de variables: consultar, crear, editar, activar o desactivar | ✔ | ✖ | ✖ | ✖ | Código permanente; unidad y tipo fijos si está en uso |

## 6. Pendientes para el cierre correspondiente

Se conservan los identificadores I-1 a I-7 y C-1 a C-7, clasificados en tres grupos.

### Controles críticos (obligatorios antes de habilitar el flujo en producción)

| Id | Origen | Requisito |
|---|---|---|
| CR-1 | I-4 / D4-6 | **Implementado y probado en SQLite** (5 pruebas en `MantenimientoPorUsoTest`). Pendiente solo de la ratificación formal de D4-6 y de la regresión en Percona (VI-9). |
| CR-2 | I-3 / D4-5 | Ratificación formal de la matriz. Las policies vigentes ya coinciden con P-1 y P-2, salvo la fila de corrección (CR-1). |
| CR-3 | C-3 | Certificar en Percona `lockForUpdate`, las inserciones condicionales y las UNIQUE bajo concurrencia: hitos, `abierto_plan_id`, `abierta_clave` y `token_envio`. |
| CR-4 | C-6 | Certificar el cálculo de atraso (72 h) y de ritmo imposible con instantes UTC y el reloj del servidor, sin modificar la zona horaria global. |

Requisitos de CR-1, cubiertos por la implementación:
- (a) El autor no corrige una lectura `en_revision`; tampoco otro Supervisor: primero se revisa.
- (b) Un Supervisor distinto del autor valida, rechaza o devuelve la lectura para corrección, conservando el registro original, el motivo y el responsable de la decisión. El rechazo es terminal; la devolución permite la corrección vinculada.
- (c) Toda lectura que corrija a otra que requería revisión independiente nace `en_revision` con `revision_heredada` (y `atraso`, si correspondía), aunque cambie la fecha.
- (d) Auditoría de cada paso (`lectura_medidor.devuelta`, `lectura_medidor.revisada`, `lectura_medidor.corregida`, `lectura_medidor.registrada`) y aviso interno al autor de una lectura devuelta.
- (e) Sin autoaprobación (tampoco por la cadena de correcciones), sin duplicados (actualización condicional y UNIQUE de `corrige_lectura_id`) y sin acceso por identificadores ajenos (policies con el proceso del activo).

### Mejoras de interfaz

| Id | Origen | Mejora |
|---|---|---|
| UI-1 | I-2 / D4-3 | Mostrar ciclo, hito, criterio alcanzado y umbral de las ocurrencias por uso en el listado del plan (`OcurrenciaMantenimiento::descripcionHito()` ya existe). |

### Validaciones de integración

| Id | Origen | Validación |
|---|---|---|
| VI-1 | I-1 | Crear un ticket desde una alerta de condición: depende de M7/B-01, que no se copió ni fusionó. Hoy solo se vinculan tickets u órdenes existentes. |
| VI-2 | I-5 | **Completada localmente** (29/11/2026): la Fase 4 está incorporada al directorio de trabajo del árbol principal (`C:\Docker_php8\SIGO`, rama `fix/sigo-selector-compromiso-gasto`), sin commits. Pendiente solo la consolidación del historial Git, que requiere autorización separada. |
| VI-3 | I-6 | Aplicar la migración sobre datos existentes: requiere revisión y autorización separadas. |
| VI-4 | I-7 | **Resuelta** en el commit `7638920` (base de la Fase 5): la prueba `ContratosCompromisosM102Test::test_contrato_nuevo_con_presupuesto_no_se_formaliza_sin_cobertura_activa_autorizada` usa la fecha civil de Honduras (`Operacion::hoy()`) en lugar de `now()` en UTC. Era un cambio local previo del árbol principal, ajeno a la Fase 4; no se modificaron reglas contractuales ni financieras. |
| VI-5 | C-1 | Orden de la sustitución de índices en Percona: `ocurr_mnt_plan_hito_unique` antes de retirar `ocurr_mnt_plan_fecha_unique`, con la clave foránea de `plan_mantenimiento_id` indexada en todo momento. |
| VI-6 | C-2 | `->change()` a NOT NULL de `clave_hito` y relleno por lotes sobre el volumen real. |
| VI-7 | C-4 | Precisión DECIMAL(16,3) y colación de las claves de deduplicación e idempotencia. |
| VI-8 | C-5 | `down()` con claves foráneas por nombre en MySQL y su negativa cuando hay historial. |
| VI-9 | C-7 | Ejecutar la suite afectada contra Percona en un entorno aislado y autorizado. |

Comportamiento heredado ajustado en las pruebas existentes durante la implementación, con su justificación:
- Un plan por uso sin medidor reporta un error `medidor_id`; antes era un impedimento genérico de horómetro.
- Las formas uso y combinada son admisibles en `CalendarioPreventivo`.
- Las inserciones directas de ocurrencias en las pruebas incluyen `clave_hito`.
- `HistorialMovimientosReservaE22Test` admite explícitamente esta migración como posterior a la E22.

## 7. Estado de la implementación

- **CR-1:** implementado y probado (5 pruebas nuevas; la prueba de corrección anterior se ajustó porque dependía del comportamiento que CR-1 prohíbe).
- **Pruebas dirigidas en el árbol principal:** `tests/Feature/Mantenimiento` (73, incluidas las 21 de `MantenimientoPorUsoTest`), `tests/Unit/Mantenimiento` (7), Activos (24), Catalogo (48), Calendario (32), Operaciones (56), Ordenes (70), Notificaciones (16), Reportes (45), Procesos (26), Usuarios (44), Dashboard (15), `MigracionesM6Test` (4) y `HistorialMovimientosReservaE22Test` (15): todas OK.
- **Regresión general única en el árbol principal:** 1549 pruebas, 24016 aserciones, sin fallos. SQLite en memoria: no certifica Percona.
- **Comprobaciones estáticas:** `php -l` (78 archivos PHP), Pint `--test` y `git diff --check` limpios; archivos nuevos en UTF-8, LF y con salto de línea final.
- **Git:** sin commits, merges, push ni despliegues; índices sin entradas preparadas.
- No se modificó la zona horaria ni ninguna variable global del servidor.

## 8. Integración local en el proyecto principal (29/11/2026)

- **Origen:** worktree `C:\Docker_php8\SIGO-fase4-mantenimiento` (`feature/sigo-11-fase4-mantenimiento`), conservado íntegro. **Destino:** `C:\Docker_php8\SIGO` (`fix/sigo-selector-compromiso-gasto`). Ambos sobre `4522cbb`.
- **Respaldos verificados (SHA-256):** `C:\Docker_php8\SIGO-respaldos\integracion-fase4-20261129-1833`, con copias y manifiestos de ambos árboles, parches de los cambios rastreados y huellas de solo lectura de B-01 y d040507. Sin `.env`, `vendor`, `public/build` ni datos privados.
- **Método:**
  - Parche `git diff --binary` de los 35 archivos rastreados, que incluye la eliminación intencional de `app/Enums/UnidadUso.php`, sustituida por `app/Support/Medicion/UnidadUso.php`, más copia controlada de los 62 archivos nuevos.
  - Ensayo previo sobre una exportación limpia de `HEAD`; `git apply --check` en el destino y comprobación de que ninguna ruta nueva existía.
  - Aplicación solo en el directorio de trabajo, sin tocar el índice.
- **Conflictos:** ninguno. Ningún archivo de la Fase 4 estaba modificado ni sin rastrear en el árbol principal, y los 22 cambios previos de este siguen idénticos a su respaldo.
- **Verificación:** las 97 rutas de la Fase 4 coinciden byte a byte entre origen y destino.
- **Migración:** `2027_12_01_000001_crear_medicion_y_uso_d03_d08.php` es la última de las 52. Incluye la columna `motivo_correccion` (CR-1). No se ejecutó en bases persistentes, Oracle Cloud, CloudPanel ni Percona; solo en SQLite en memoria dentro de las pruebas.

## 9. Base de la Fase 5

- **Rama base:** `feature/sigo-11-base-fase5`, creada desde `4522cbb` con commits locales por tema (sin push ni merge):
  1. documentación de decisiones D-01 a D-12 y cierre funcional;
  2. control de fallos de envío de correo de acceso (M1);
  3. importe vigente en el selector de compromisos del gasto (M10.3), que resuelve VI-4;
  4. Fase 4 integrada (este documento), con CR-1;
  5. actualización de `AGENTS.md` con la base vigente.
- **Regla:** todo desarrollo nuevo (Fase 5 en adelante) parte de `feature/sigo-11-base-fase5` o de un commit posterior suyo. No crear ramas ni worktrees desde `4522cbb`, `feature/sigo-redisenio`, `fix/sigo-selector-compromiso-gasto` ni `main`, que no contienen la Fase 4.
- **Worktrees anteriores a la base**, conservados sin cambios:
  - `C:\Docker_php8\SIGO-b01-auditor` (B-01);
  - `C:\Docker_php8\SIGO\.worktrees\d040507` (B-02/B-04);
  - `C:\Docker_php8\SIGO-fase4-mantenimiento` (origen de la integración; su copia de este documento no incluye la resolución de VI-4 ni esta sección).

  Todos parten de `4522cbb`. Antes de integrar B-01 o d040507 hay que incorporar esta base, con autorización y resolviendo los conflictos sin perder trabajo.
- **Fuera de la base:** `.worktrees/d040507/` es un worktree, no un archivo del proyecto; queda sin rastrear.
