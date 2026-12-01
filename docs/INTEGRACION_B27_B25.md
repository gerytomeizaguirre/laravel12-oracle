# Integración controlada B-27 y B-25

Se integraron en `C:\Docker_php8\SIGO-fase6` (rama `feature/sigo-11-fase6-integracion`, base `21ee99bab12cd7a8ff7b129707c33dbb6808afae`, código confirmado en `9704e02f8028b158e99bda1610de81ed3564d821`):

- B-27, primera verificación válida y ciclos de resolución (M7);
- B-25, períodos de indisponibilidad por activo (M3, M6).

Integrarlas no completa ninguna: **B-27 PARCIAL** y **B-25 PARCIAL** (sección 7). `AVANCE_B27.md` y `AVANCE_B25.md` se conservan íntegros.

## 1. Orígenes

| Origen | Rama | HEAD | Entrega real (inventariada) |
|---|---|---|---|
| `C:\Docker_php8\SIGO-b27` | `feature/sigo-11-b27` | `21ee99b` | 4 modificados y 3 nuevos, sin eliminados |
| `C:\Docker_php8\SIGO-b25` | `feature/sigo-11-b25` | `21ee99b` | 8 modificados y 12 nuevos, sin eliminados |

Los dos orígenes parten del mismo commit que el destino y tenían el índice limpio.

**Respaldo:** `C:\Docker_php8\SIGO-respaldos\integracion-b27-b25-20261201-162759`.

Contenido del respaldo:

- inventarios;
- copias de los 27 archivos;
- `cambios-seguidos.patch` y `cambios-completos.patch` (incluyen los no seguidos), escritos sin recodificar;
- `estado-git.txt`;
- `SHA256SUMS.txt` (34 entradas; SHA-256 del manifiesto `E9CC26E4084A2E67B72590AF4750DA8928631D82385451E843D5CBD7E445E338`).

Verificaciones realizadas:

- manifiesto recalculado sin discrepancias;
- copias idénticas a los orígenes;
- cada parche completo, aplicado sobre una extracción limpia de `21ee99b`, reproduce sus 7 y 20 archivos sin discrepancias.

Al terminar, los orígenes se compararon de nuevo con el respaldo (sección 5).

## 2. Conflictos resueltos

**Ensayo:** copia aislada de `21ee99b`. Primero se aplicó y confirmó B-27; después se aplicó B-25 contra el mismo ancestro.

**Único archivo común:** `docs/CIERRE_FUNCIONAL_SIGO_1_1.md`. Se aplicó sin conflicto: cada entrega cambia solo su fila. En el resultado:

- B-27 y B-25 conservan su fila de origen, actualizada después con la referencia a esta integración;
- B-19, B-20 y B-28 son idénticas a la base.

**Archivos compartidos con otros módulos:** se aplicaron sin conflicto y se revisaron.

| Archivo | Revisión |
|---|---|
| `RegistrarAuditoria.php` | Solo añade `periodo_indisponibilidad` a las listas de campos y valores; las entradas anteriores no cambian. |
| `routes/web.php` | Solo añade `require routes/indisponibilidad.php` dentro del grupo autenticado de activos. No hay nombres de ruta repetidos en la aplicación (probado). |
| `ActivoPolicy.php` | Añade `abrir`, `cerrar` y `corregirIndisponibilidad` con `FacultadesMedicion`, que excluye al Administrador y al Auditor. No cambia los permisos existentes. |
| `Activo.php` | Añade `periodosIndisponibilidad()`. |
| `TicketController::show`, `IndicadoresTicket`, `tickets/show.blade.php` | Solo los toca B-27. |

Ajustes de la integración:

- **Comentario desactualizado** en `IntegracionCiclosB19B20B28Test` («sin cambios hasta B-27»): se reemplazó por la descripción vigente. La aserción no cambió.
- **Prueba cruzada nueva:** `tests/Feature/Integracion/InteraccionesB27B25Test.php`.

## 3. Componentes integrados

- **B-27:**
  - `CiclosTicket`: reconstruye los ciclos (registro, solicitante, rectificación y conformidad invalidada), calcula la primera verificación conforme no rectificada y ofrece una consulta agregada preparada para M11;
  - `IndicadoresTicket`: la resolución se conserva tras una reapertura y se desplaza tras una rectificación; añade los campos de verificación válida, rectificaciones, ciclos y cierre sin intervención;
  - tabla accesible de ciclos en la ficha del ticket.
  - **No se conecta** con `IndicadoresOficiales`, paneles, centro de mando ni exportaciones mientras D-11 §4 no esté ratificada. No cambian los criterios de «resuelto» ni las reglas de primera atención.
- **B-25:**
  - `GestionarIndisponibilidad` abre, cierra y corrige con el activo bloqueado; las instantes de apertura y cierre los fija el servidor en UTC.
  - Causa y clasificación programada/no programada, con correcciones auditadas (valores anteriores, motivo, revisión, token).
  - Idempotencia por token y un único período abierto por activo (`abierto_activo_id` único).
  - Historial paginado.
  - Permisos: Supervisor del proceso abre, cierra y corrige; el Operador con actividad vigente en una orden del activo solo abre; el Auditor solo consulta; el Administrador no actúa.
  - Advertencias de estado técnico, sin cambiarlo automáticamente.

## 4. Migración B-25

`2028_08_01_000001_crear_periodos_indisponibilidad_b25.php` es aditiva y crea dos tablas:

- **`periodos_indisponibilidad`:** FK restrictivas a `activos` y `users`, `abierto_activo_id` único nullable, tokens únicos e índices por activo y fecha.
- **`correcciones_periodo_indisponibilidad`:** FK restrictiva al período y unicidad `(período, revisión)`.

Comportamiento comprobado:

- **Orden:** se ejecuta después de las migraciones `2028_07_01_000001` (B-19/B-20) y `2028_07_01_000002` (B-28). Lo prueban `InteraccionesB27B25Test` y la lista de `HistorialMovimientosReservaE22Test`.
- **Reversión:** se niega si hay períodos o correcciones. Sobre un historial existente de tickets y activos sin períodos, se revierte y se reaplica sin alterarlo (probado). `MigracionCiclosB19DownTest` revierte antes las migraciones posteriores a B-19.
- **Solapamiento:** no hay restricción SQL de intervalos. Se evita porque no puede haber dos períodos abiertos (índice único y bloqueo del activo) y porque las instantes las fija el servidor; los inicios retrospectivos están bloqueados por D-03 §2.5.
- **Pruebas:** solo en SQLite `:memory:`. No se ejecutaron migraciones persistentes y no se modificaron migraciones históricas.

## 5. Resultados de pruebas

Pruebas dirigidas en el ensayo, una suite a la vez, todas sin fallos:

| Suite | Pruebas | Aserciones |
|---|---|---|
| Integracion (incluye `InteraccionesB27B25Test`, 6 pruebas) | 16 | 261 |
| Tickets (B-27, B-19/B-20/B-28, M7.4) | 110 | 1746 |
| Activos (incluye B-25) | 37 | 480 |
| Ordenes | 77 | 1459 |
| Operaciones | 59 | 492 |
| Mantenimiento | 79 | 1282 |
| Seguridad (auditoría y bitácora) | 21 | 281 |
| Dashboard | 22 | 687 |
| Indicadores | 5 | 55 |
| Reportes | 47 | 3049 |
| Tendencias | 9 | 84 |
| `HistorialMovimientosReservaE22Test` | 15 | 93 |
| `AlcanceAuditorB01Test` | 6 | 30 |

`InteraccionesB27B25Test` comprueba:

1. Abrir, cerrar y corregir períodos del activo no altera los ciclos, los tiempos ni la auditoría de sus tickets, y la reapertura del ticket no toca los períodos. Los historiales de ambas fichas son coherentes.
2. Los 90 minutos manuales de una intervención (flujo M5/M7 real) no se suman al período de 3 minutos, y la intervención no se vincula a períodos.
3. El Administrador y el Auditor no abren, cierran ni corrigen períodos, no verifican tickets ni deciden rectificaciones, y conservan la lectura. Una cuenta desactivada pierde la sesión antes de la acción.
4. Con la asignación revocada no hay actos. Con el proceso inactivo no hay aperturas nuevas, pero continúan el cierre del período y la verificación anteriores. El Administrador no recupera facultades.
5. La migración se aplica en orden y solo se revierte sin períodos.
6. No hay nombres de ruta repetidos, las rutas exigen autenticación y la auditoría no contiene textos libres. Los valores de los períodos se limitan a `activo_id` y `programada`, así que no se expone información económica.

Comprobaciones en `SIGO-fase6`:

- `php -l` en los 22 PHP cambiados, Pint (`--test`) y `git diff --check`: correctos.
- Compilación Blade de `tickets/show`, `activos/show` y `activos/indisponibilidad`: sin errores.
- Build Vite aislado del README (entorno inexistente): correcto, con assets en `public/build` (ignorado).

Identidad: los 28 archivos de código, pruebas y documentos transferidos coinciden por SHA-256 con el ensayo validado. Después de la transferencia solo cambiaron documentos: las filas B-27 y B-25 de la matriz y este archivo.

**Regresión completa sobre `SIGO-fase6`** (bloques secuenciales, **no una ejecución monolítica**):

- Ejecución: una sola instancia de PHPUnit a la vez, con PHP 8.4 y SQLite `:memory:`, sin `.env`.
- Inventario: 190 archivos de prueba asignados a 16 bloques, cada uno ejecutado exactamente una vez (0 sin asignar, 0 duplicados).
- JUnit: 16 informes con **1913 pruebas y 30 213 aserciones; 0 fallos, 0 errores, 0 omitidas y 0 advertencias**. Los 16 bloques terminaron con código 0.
- Alcance: esta validación conjunta sustituye a las regresiones individuales de cada entrega (1894 y 1898 pruebas), que no bastan por sí solas.

## 6. Dependencias disponibles para B-26

- `Activo::periodosIndisponibilidad()`.
- `PeriodoIndisponibilidad`: `id`, `activo_id`, `inicio_real_at`, `fin_real_at`, `inicio_registrado_at`, `fin_registrado_at`, `programada`, `revision` y sus `correcciones()`.
- `intervenciones_mantenimiento.indisponibilidad_minutos` queda como legado: no se suma a los períodos ni se convierte en uno (probado). B-26 no se implementó.
- B-26 deberá asociar cada intervención a un período del mismo activo, verificar el intervalo, decidir si admite períodos abiertos y retirar el tiempo manual nuevo sin contar dos veces el legado.

## 7. Decisiones pendientes

No se ratificó nada y se mantiene la configuración conservadora.

- **B-27:**
  - marca oficial de «resolución verificada» (D-11 §4), que bloquea su conexión con M11;
  - tratamiento de la conformidad invalidada frente a la rectificación;
  - período de «resueltos» en M11;
  - cierre sin intervención reabierto y atendido después;
  - además siguen abiertos el plazo de 168 horas de B-19, las rectificaciones pendientes tras una reapertura, las exclusiones adicionales de verificadores y la continuidad en estructuras inactivas.
- **B-25:**
  - D-03 §2.5: catálogo de causas y evidencia para inicios retrospectivos; la corrección de fechas está deshabilitada;
  - vínculos con tickets, órdenes e intervenciones (B-26);
  - disponibilidad porcentual, MTBF y OEE (D-11) no se calculan.
- **Comunes:** D-10 (avisos) y los parámetros SLA (B-21/B-29).

Estado: **B-27 PARCIAL**, pendiente de D-11 §4 y de los demás criterios documentados. **B-25 PARCIAL**, pendiente de D-03 §2.5 y de la certificación Percona.

## 8. Riesgos

- **Ficha del ticket y del activo:** `TicketController::show`, `tickets/show.blade.php` y `activos/show.blade.php` concentran cambios de varias brechas; las próximas entregas deberán unirlos con cuidado.
- **Comparación de identificadores en B-25:** se normaliza la representación decimal de `int|string` antes de comparar; `42` y `"42"` son la misma identidad, mientras `"042"` y `"4.2e1"` se rechazan. La prueba dirigida cubre estas variantes. La certificación del driver Percona sigue pendiente.
- **Solapamientos:** dependen de las instantes del servidor y del bloqueo del activo, no de una restricción SQL de intervalos.
- **Consolidación:** el código y las pruebas están en `9704e02f8028b158e99bda1610de81ed3564d821`; los informes JUnit y manifiestos se conservan fuera de Git en `C:\Docker_php8\SIGO-respaldos\consolidacion-b27-b25-20261201`.

## 9. Certificaciones necesarias en Percona 8.4

- **B-25:**
  - aperturas simultáneas desde conexiones independientes: `lockForUpdate` del activo, índice único `abierto_activo_id`, reintentos y deadlocks;
  - cierres y correcciones concurrentes con tokens y revisión;
  - FK restrictivas y `dateTime(6)`;
  - reversión con datos representativos.
- **B-27:**
  - consulta agregada (`min(id)` agrupado con `NOT EXISTS`), sus planes e índices;
  - lecturas concurrentes con rectificaciones y reaperturas;
  - precisión de `created_at` en los minutos y en la asociación de las reaperturas invalidadas.
- **Ambas:** orden de las migraciones `2028_07_01_000001` → `000002` → `2028_08_01_000001` y su reversión sobre una copia de datos sintéticos.

## 10. Consolidación final

La revisión detectó una dependencia de tipos de ID entre PDO SQLite y MySQL/Percona en `GestionarIndisponibilidad`. Se sustituyeron las comparaciones estrictas de IDs por una comparación de su representación decimal exacta, sin conversión numérica, y se añadió una prueba para enteros, cadenas decimales y variantes no equivalentes. No se modificaron fechas, permisos, migraciones ni reglas de B-27.

Tras esta corrección, la prueba dirigida B-25 pasó con **14 pruebas y 63 aserciones**. La regresión completa se repitió secuencialmente en 16 bloques con **190 archivos ejecutados exactamente una vez, 1914 pruebas y 30 219 aserciones; cero fallos, errores y omisiones**. Los 16 informes JUnit y su inventario están en `C:\Docker_php8\SIGO-respaldos\consolidacion-b27-b25-20261201\regresion-final`. Pasaron `php -l` en los 25 archivos PHP y Pint `--test`; `git diff --check` no encontró errores.

Los informes originales de la integración (1913 pruebas y 30 213 aserciones) se conservaron en la misma carpeta de respaldo. Las copias fuente B-25 y B-27 coincidían con los manifiestos originales antes de la corrección. No existía un manifiesto separado para los ajustes de integración y la prueba cruzada; por eso la nueva regresión valida el código consolidado. La certificación de tipos, bloqueos y concurrencia en Percona 8.4 sigue pendiente.

La misma carpeta contiene dos manifiestos añadidos después:

- `SHA256SUMS-regresion-final.txt` (49 archivos de la regresión final);
- `SHA256SUMS-codigo-9704e02.txt` (25 archivos del commit de código). La última edición de código fue a las 16:53:36, antes de que empezara la regresión final (16:54:14), y no hubo cambios entre la regresión y el commit.
