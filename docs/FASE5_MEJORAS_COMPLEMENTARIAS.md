# SIGO 1.1 — Fase 5: mejoras complementarias

Rama `feature/sigo-11-fase5` (worktree `C:\Docker_php8\SIGO-fase5`), base `74effdd`. Sin commits. Las migraciones nuevas solo se ejecutaron en SQLite `:memory:` durante las pruebas.

## 1. Alcance implementado

| Mejora | Rutas | Piezas principales | Pruebas |
|---|---|---|---|
| 1. Códigos QR autenticados (D-09, B-14) | `qr.manual`, `qr.buscar`, `qr.resolver` (`/q/{token}`), `qr.activo.*`, `qr.recurso.*` | `CodificadorQr`, `CodigoQr`, `CodigoQrPolicy`, `GestionCodigosQr`, `ResolverCodigoQr`, `QrController`, migración `2028_01_10_000001` | `tests/Unit/Qr/CodificadorQrTest.php` (11), `tests/Feature/Qr/CodigosQrTest.php` (10) |
| 2. Inspecciones dinámicas | `plantillas-inspeccion.*`, `inspecciones.*` | 7 modelos, `GestionPlantillasInspeccion`, `RegistrarInspeccion`, 2 Policies, 2 Form Requests, migración `2028_01_20_000001` | `tests/Feature/Inspecciones/InspeccionesTest.php` (9) |
| 3. Centro de mando ejecutivo (M11) | `centro-mando` | `Queries/Dashboard/CentroMando` (reutiliza `PanelOperativo`), `CentroMandoController` | `tests/Feature/Dashboard/CentroMandoTest.php` (6) |
| 4. Planificación visual Gantt (M5/M8) | `gantt.cartera`, `gantt.orden`, `gantt.proyecto` | `EscalaGantt`, `CronogramaGantt`, `GanttController`, componentes `x-gantt.*` | `tests/Feature/Planificacion/GanttTest.php` (12) |

Todas las rutas nuevas están en `routes/complementarias.php`, incluido desde `routes/web.php` dentro del grupo autenticado (`auth`, `cuenta.activa`, `auth.session`). Menú y rutas usan las mismas Policies.

### 1.1 Códigos QR

- El QR contiene solo `https://<app>/q/<token>`, donde el token son 32 bytes aleatorios en base64url (43 caracteres). No se deriva del ID ni del código, no se registra en la bitácora y está oculto en la serialización del modelo.
- Para escanear se exige sesión. Sin sesión, el usuario va al inicio de sesión y después vuelve al QR (`redirect()->intended`). La ficha se abre solo si `ActivoPolicy::view` o `RecursoPolicy::view` lo permiten. Un identificador inexistente, invalidado o de una ficha ajena devuelve exactamente la misma respuesta 404.
- Alternativa manual (RF-108): `/q` acepta el código de negocio, el identificador impreso o la URL, con el mismo alcance. Ambas rutas tienen límite de frecuencia (30 por minuto).
- Hay un solo QR vigente por ficha: `clave_vigente` es única, y la coherencia la imponen un CHECK en MySQL/Percona o disparadores en SQLite. Regenerar exige motivo e invalida el anterior. Invalidar sin sustituir también exige motivo. Ambas acciones quedan auditadas (`activo|recurso.qr_generado|qr_regenerado|qr_invalidado`) con identificadores internos, nunca con el token. Los invalidados no se reactivan ni se borran.
- Etiqueta: un SVG estático generado en el servidor por un codificador propio (modo byte, nivel M, versiones 1–10), sin dependencias nuevas. Se descarga como adjunto privado, con `nosniff`.
- Verificación del codificador: vectores publicados de Reed-Solomon, de formato y de versión, más un decodificador independiente escrito en la prueba que recorre la matriz, desenmascara, desintercala, comprueba la corrección de errores y recupera el contenido.

### 1.2 Inspecciones dinámicas

- Plantillas: identidad con código permanente y tipo de activo opcional (también permanente). El contenido (nombre, instrucciones y preguntas) vive en versiones inmutables. Editar publica la versión N+1 con `version_base` y bloqueo optimista. Hay tres tipos de pregunta: sí/no (con respuesta esperada opcional), medición (unidad y rango opcional) y texto. Cada pregunta puede ser obligatoria y exigir foto.
- Registro en un solo paso, idempotente por `token_envio` (`RegistrarEnvioUnico`):
  - Contexto: proceso de su alcance → subárea opcional → activo opcional, con el mismo patrón de filas bloqueadas que los tickets.
  - Trabajo: orden visible del mismo proceso y actividad visible de esa orden (el Operador, solo las suyas).
  - Versión: solo la vigente de una plantilla activa. Si se publicó otra mientras el formulario estaba abierto, se pide reabrirlo.
  - Respuestas: deben pertenecer a la versión; se rechazan IDs manipulados.
- Resultado mecánico: no conforme si alguna respuesta incumple su criterio o si hay hallazgos; conforme en otro caso.
- Confirmación: actor de la sesión, instante del servidor y SHA-256 del contenido confirmado (contexto, versión, respuestas, hallazgos, SHA-256 de cada foto, observaciones, resultado). La ficha recalcula la huella y muestra si coincide.
- Fotos: JPG o PNG de hasta 10 MB y 5 por pregunta. Se guardan en el disco privado mediante `ArchivosPrivados`, con nombre UUID y descarga autorizada (`nosniff`, `no-store`). Si la transacción falla, se borran (compensación).
- Inmutabilidad: inspecciones, respuestas, fotos, hallazgos, versiones y preguntas se protegen en dos niveles. En el modelo, el trait `RegistroInmutable` lo impide; en la base, disparadores `BEFORE UPDATE/DELETE` en SQLite y MySQL/Percona.
- No se crean órdenes, tickets ni sanciones, y no cambia el estado técnico del activo. Las pruebas lo verifican.
- Bitácora: `plantilla_inspeccion.*` e `inspeccion.registrada` guardan identificadores, conteos, resultado y la huella. Enunciados, respuestas, observaciones y descripciones de hallazgos no se copian.
- Permisos nuevos en `Rol`:
  - `inspecciones.consultar` (todos los roles, con su alcance);
  - `inspecciones.registrar` (Supervisor y Operador);
  - `inspecciones.administrar` (Administrador).

  `RolTest` se actualizó porque el Administrador no recibe `inspecciones.registrar`.
- Visibilidad: procesos con asignación explícita activa (Administrador global). El Operador ve solo las inspecciones que registró.

### 1.3 Centro de mando

- Reutiliza `PanelOperativo` sin modificarlo y añade conteos directos de estado. Cada conteo usa el `visiblePara` de su entidad y los mismos filtros de área y proceso, validados contra el alcance.
- Muestra:
  - Trabajo pendiente según D-11 §2.2 (pendientes = vencidas + en plazo, cada orden una vez).
  - Órdenes y actividades por estado.
  - Activos por estado técnico, con lista de averiados o fuera de servicio, sin llamarlos «críticos».
  - Planes, ocurrencias pendientes y vencidas, y preventivas abiertas.
  - Intervenciones realizadas en el período, por fin real en límites civiles de Tegucigalpa convertidos a UTC.
  - Tickets, correctivos y alertas de condición.
  - Costos: la misma sección y consulta que el panel, solo con `presupuestos.consultar`.
- No calcula disponibilidad %, MTBF, OEE, cumplimiento preventivo %, tiempo de cierre técnico ni SLA. La interfaz indica por qué.
- Acceso: Administrador, Supervisor y Auditor (`CentroMando::disponiblePara`). El Operador conserva su panel.

### 1.4 Gantt

- Solo lectura sobre las fechas existentes:
  - cartera: órdenes visibles que se solapan con el rango;
  - orden: sus actividades visibles;
  - proyecto: hitos y entregables planificados, dentro del período de su orden central.
- El avance usa las reglas existentes (`Operacion::avance`, `Actividad::avance`, `IndicadoresEntregablesProyecto`). No se dibujan dependencias, porque SIGO no las registra, y la vista lo indica.
- No hay escrituras: un POST devuelve 405 y la prueba comprueba que los datos quedan iguales. Cada vista muestra una tabla accesible junto a las barras.

## 2. Decisiones provisionales que deben ratificarse

1. **QR (D-09 §8).** Generar, regenerar e invalidar quedan en manos de quien ya administra la ficha (`ActivoPolicy::update` o `RecursoPolicy::update`). Falta ratificar la política de invalidación y regeneración.
2. **Inspecciones.**
   - Firma: hoy es una confirmación autenticada; falta decidir firma manuscrita, contrafirma o firma avanzada.
   - Inspectores: solo Supervisor y Operador asignados.
   - Anulación y corrección: inmutables, sin anulación ni corrección.
   - Hallazgos: sin flujo de seguimiento.
   - Resultado: regla binaria mecánica.
   - Archivos: los formatos son los de la propuesta MVP.
3. **Centro de mando.** Excluir al Operador es provisional. «Activos críticos» requiere un campo o una regla de criticidad que no existe.
4. **Gantt.** Las dependencias entre actividades no existen en el modelo de datos y no se crearon.

## 3. Dependencias de otras brechas

- **B-01 (alcance del Auditor):** QR, inspecciones, centro de mando y Gantt delegan en `visiblePara` y en las Policies existentes, así que heredarán automáticamente la restricción cuando B-01 se integre. Hasta entonces, el Auditor ve órdenes de forma global, como en el resto de SIGO.
- **B-14 / D-09:** ratificación de la política del §8 y prueba con un escáner físico.
- **B-16 y D-11 §4:** cumplimiento preventivo % y tiempo de cierre técnico.
- **B-25:** disponibilidad (períodos de indisponibilidad); MTBF y OEE quedan fuera de la versión 1.1.
- **B-21:** límites de SLA. **B-23 / D-05:** alcance económico; los costos siguen `presupuestos.consultar`. **B-07:** comprometido con cumplimientos o liberaciones parciales.
- **B-15:** la evolución de archivos privados afectaría a las fotos de inspección.

## 4. Posibles conflictos al integrar

Archivos compartidos con otras ramas:
- `routes/web.php`: una sola línea `require`.
- `resources/views/components/layouts/cuenta.blade.php`: cinco entradas de menú.
- `app/Actions/Seguridad/RegistrarAuditoria.php`: listas blancas y `registrarInspeccion`.
- `app/Enums/Rol.php` y `tests/Unit/RolTest.php`.
- Vistas `show` de activos, recursos, operaciones y proyectos: enlaces.
- `tests/Feature/Recursos/HistorialMovimientosReservaE22Test.php`: lista de migraciones posteriores.

Las migraciones 2028 se ordenan después de la de la Fase 4.

## 5. Validaciones pendientes para la Fase 6

- Leer etiquetas impresas con escáneres y celulares reales (iOS y Android) y probar el flujo QR → inicio de sesión → ficha en dispositivos.
- Ejecutar `npm run build` con las clases Tailwind nuevas. El worktree no tiene `node_modules` y en esta fase se usó un manifiesto copiado, solo para las pruebas.
- Certificar en Percona 8.4: CHECK de `codigos_qr`, disparadores de inmutabilidad (privilegio `TRIGGER` y `log_bin_trust_function_creators` si aplica) y concurrencia de `lockForUpdate` en la generación de QR y el versionado de plantillas.
- Pruebas E2E y de accesibilidad con teclado y lector de pantalla, sobre todo del formulario de inspección en el celular y de la cámara (`capture`).
- Revisión integral de D-01..D-12 y de seguridad. Ratificar las decisiones de la sección 2.
- Regresión completa: en esta fase solo se ejecutaron las suites afectadas (sección 6).

## 6. Comprobaciones ejecutadas

- `vendor/bin/phpunit` con PHP 8.4.28 (`C:\php84\php.exe`) y SQLite `:memory:`:
  - mejoras: 48 pruebas y 444 aserciones;
  - suites afectadas: Recursos, Activos, Dashboard, Unit, Planificación, QR, Inspecciones, `ProyectosM81Test` y `MantenimientoPorUsoTest`, con 436 pruebas;
  - Operaciones, Proyectos, Usuarios, Certificación y Despacho, con 271 pruebas.

  Todas superadas.
- `php -l` sobre los 46 archivos PHP nuevos o modificados; `vendor/bin/pint --test` aprobado; `git diff --check` sin errores.
- No se ejecutaron migraciones sobre bases persistentes, ni se leyó `.env`, ni se instalaron dependencias.

## 7. Integración local en el proyecto principal (29/11/2026)

- **Origen:** worktree `C:\Docker_php8\SIGO-fase5` (`feature/sigo-11-fase5`), conservado íntegro con sus 67 cambios. **Destino:** `C:\Docker_php8\SIGO` (`feature/sigo-11-base-fase5`). Ambos sobre `74effdd`. El destino estaba limpio, salvo `.worktrees/d040507/`, que no es un archivo del proyecto.
- **Respaldos verificados (SHA-256):** `C:\Docker_php8\SIGO-respaldos\integracion-fase5-20261129-2000`. Contiene:
  - copia de los 67 archivos del origen y versión previa en el destino de los 10 que se modificaron;
  - parche binario de los cambios rastreados;
  - manifiestos completos de ambos árboles;
  - huellas de solo lectura de B-01, d040507 y Fase 4;
  - manifiesto del propio respaldo.

  Sin `.env`, `vendor`, `public/build` ni datos privados.
- **Método:**
  - Parche `git diff --binary` de los 10 archivos rastreados y copia controlada de los 57 archivos nuevos.
  - Ensayo previo sobre una exportación limpia de `HEAD`. Se hizo con `core.autocrlf=false`: con la conversión global activa, tanto `git archive` como `git apply` fuera del repositorio escribían CRLF, aunque el contenido era idéntico.
  - `git apply --check` en el destino y comprobación de que ninguna ruta nueva existía.
  - Aplicación solo en el directorio de trabajo, sin tocar el índice.
- **Conflictos:** ninguno. Fuera de las 67 rutas, ningún archivo del destino cambió respecto a su manifiesto previo. Los worktrees B-01, d040507 y Fase 4 conservan exactamente su huella.
- **Verificación:** las 67 rutas de la Fase 5 coinciden byte a byte entre origen y destino. La única excepción es esta sección, añadida después solo en la copia del destino.
- **Pruebas en el árbol principal:**
  - dirigidas: 87 pruebas;
  - regresión general única: 1597 pruebas y 24 460 aserciones, sin fallos.

  SQLite en memoria: no certifica Percona.
- **Comprobaciones estáticas:** `php -l` (46 archivos), Pint `--test` y `git diff --check` limpios. Los 57 archivos nuevos están en UTF-8, LF, sin BOM y con salto de línea final.
- **Migraciones:** `2028_01_10_000001_crear_codigos_qr_d09.php` y `2028_01_20_000001_crear_inspecciones_dinamicas.php` son las últimas. No se ejecutaron en bases persistentes, Oracle Cloud, CloudPanel ni Percona.
- **Git (en la integración):** sin commits, merges, push ni despliegues; índice sin entradas preparadas. `npm run build` sigue pendiente (sección 5). La consolidación posterior se describe en la sección 8.

## 8. Consolidación en `feature/sigo-11-base-fase5` (29/11/2026)

Commits locales autorizados sobre `74effdd`, uno por mejora, más este documento. No hubo push, merge, rebase ni despliegue.

| Commit | Contenido |
|---|---|
| `cb5ffa0` | Mejora 4: Gantt e inclusión de `routes/complementarias.php` |
| `d283ac3` | Mejora 1: QR autenticados (D-09/B-14) |
| `65a8d0a` | Mejora 3: centro de mando (M11) |
| `be47bae` | Mejora 2: inspecciones dinámicas |

- **Archivos compartidos** (menú, rutas complementarias, `RegistrarAuditoria`, ficha de activo y prueba E22): cada commit incluye solo la parte de su mejora. Las versiones intermedias se prepararon en el índice sin tocar el directorio de trabajo.
- **Verificación de cada commit antes de crearlo:** se exportó el índice a una copia aislada y se ejecutaron `php -l`, Pint `--test`, `git diff --cached --check` y las pruebas de la mejora y de las áreas afectadas.
- **Resultado:** tras el último commit de código, el contenido coincide exactamente con lo integrado y probado (regresión general de la sección 7). La lógica no cambió y no se repitió la regresión general.
- El origen `C:\Docker_php8\SIGO-fase5` y los worktrees B-01, d040507 y Fase 4 no se modificaron.
