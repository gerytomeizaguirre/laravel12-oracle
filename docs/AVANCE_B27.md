# Avance B-27 — Primera verificación válida y ciclos de resolución (M7, M11)

Worktree `C:\Docker_php8\SIGO-b27`, rama `feature/sigo-11-b27`, creado desde `21ee99bab12cd7a8ff7b129707c33dbb6808afae`. Esa base contiene B-19, B-20 y B-28 integradas. Desarrollo sin commit.

Estado: **PARCIAL**. Están implementados y probados en SQLite los componentes que no dependen de decisiones pendientes. La incorporación a los indicadores oficiales de M11 queda bloqueada hasta ratificar la marca de «resolución verificada» (D-11 §4).

## 1. Criterios exactos y fuentes

| Fuente | Texto aplicable |
|---|---|
| `CIERRE_FUNCIONAL_SIGO_1_1.md` §3.2, fila B-27 | «Primera verificación válida y ciclos de resolución» · M7, M11 · D-07, D-11 · depende de B-19 y B-28 · actual: `IndicadoresTicket` usa la conformidad vigente y `cerrado_at` · requerido: «Reconstruir ciclos; primera verificación no rectificada» · criterio: D-11 §2.3, etapa 2. |
| `AUDITORIA_B19_B31_ETAPA_A.md` | Parcial; pendiente «Historial de ciclos y primera verificación no rectificada»; diseño técnico pendiente. |
| D-07 §4.4.4 | Resolución: «desde la creación hasta la primera verificación válida, es decir, la primera resolución verificada conforme que no haya quedado rectificada». Reapertura: «no borra el tiempo de resolución anterior; se conservan los ciclos y el historial». |
| D-07 §4.4.7 | Primera atención: la primera transición de «asignado» a «en atención»; una reapertura no la reemplaza. Un cierre sin intervención queda fuera de ese indicador y se muestra aparte; el SLA de resolución sí se le aplica. |
| D-07 §4.4.8 | «La primera resolución verificada válida es la primera que no haya quedado rectificada; las verificaciones anteriores permanecen disponibles para auditoría.» «Se conservan la identidad y la fecha de cada ciclo de resolución, reapertura y rectificación. Modificar `cerrado_at` no basta.» |
| D-07 §6 | `IndicadoresTicket` debe pasar a medir la primera verificación válida no rectificada y a conservar la identidad y la fecha de cada ciclo. |
| D-11 §2.2 y §2.3, etapa 2 | Tickets: «tiempo hasta la primera atención y hasta la resolución verificada, con marcas temporales específicas». Criterio de aceptación: «primera verificación válida no rectificada; ciclos conservados tras reapertura». Los límites SLA son de B-21/B-29. |
| D-11 §4 | Pendiente de ratificar: «Marcas de primera atención y resolución verificada de tickets». |

D-07 y D-11 están acordadas funcionalmente con el usuario y pendientes de ratificación formal. El desarrollo de B-27 lo autorizó expresamente el usuario. No se ratificó ningún parámetro por cuenta propia.

Criterios derivados que se implementaron:

1. Calcular la primera verificación válida: la primera conforme por `id` que no tenga una rectificación autorizada.
2. Reconstruir los ciclos de resolución con su identidad, origen y fechas, sin usar `cerrado_at`.
3. Conservar el tiempo de resolución tras una reapertura; una rectificación lo desplaza.
4. Mantener disponibles las verificaciones rectificadas.
5. Mostrar aparte los cierres sin intervención, fuera de la primera atención.

## 2. Dependencias

| Dependencia | Estado | Uso |
|---|---|---|
| B-19 | integrada en la base | `reaperturas_ticket` (origen `solicitante`, `verificacion_ticket_id`, `created_at`, `seguimiento_ticket_id`) |
| B-28 | integrada en la base | `rectificaciones_verificacion_ticket` (estado `autorizada`), `verificaciones_ticket.ciclo`, `VerificacionTicket::rectificada()`, ciclos de origen `rectificacion` |
| B-20 | integrada en la base | `resoluciones_ticket.sin_intervencion` |
| B-21/B-29 (SLA) | bloqueadas | B-27 no calcula incumplimientos ni límites |
| D-11 §4 (marcas oficiales) | pendiente | bloquea su incorporación a `IndicadoresOficiales` |

## 3. Implementación

Sin migraciones ni escrituras: todo se reconstruye a partir de registros inmutables existentes.

### 3.1 `app/Queries/Tickets/CiclosTicket.php` (nuevo)

- **`primeraVerificacionValida(Ticket)`**: la verificación `conforme` de menor `id` que no esté rectificada. Una reapertura del solicitante o por conformidad invalidada no rectifica, así que no la desplaza.
- **`ciclos(Ticket)`**: devuelve los ciclos de resolución en orden.
  - Cada ciclo empieza en el registro o en una reapertura y termina con la verificación conforme que lo cerró. El último queda abierto si el ticket no está cerrado.
  - Datos por ciclo:
    - `numero`, origen y etiqueta;
    - `reapertura_id`, si existe;
    - `inicio` y `fin`;
    - `verificacion_id` y `ciclo_verificacion` de la verificación que lo cerró;
    - indicadores `rectificada`, `valida`, `sin_intervencion` y `abierto`;
    - recuentos de verificaciones y devoluciones del tramo.
  - Asociación de cada reapertura con la verificación que reabrió:
    - B-19 y B-28 la guardan en `reaperturas_ticket.verificacion_ticket_id`;
    - la reapertura por conformidad invalidada (`ReabrirTicketInvalidado`) no registra ciclo. Se reconoce por su seguimiento de tipo `reapertura` que ningún ciclo cita, y se asocia al cierre conforme más antiguo sin reapertura anterior a él;
    - si aparece un tramo sin reapertura reconocible (datos anómalos), se etiqueta «Reapertura sin registro de ciclo» y su inicio queda vacío: no se inventa.
- **`primerasVerificacionesValidas(Builder $tickets)`**: obtiene en una sola consulta la primera verificación válida de cada ticket de una población que acota el llamador (`visiblePara` y filtros). Está preparada para M11, pero **no se conecta** a ningún indicador oficial: no fija qué instante cuenta como «resuelto».
- **`RELACIONES`**: las relaciones que el llamador debe precargar para evitar consultas por ciclo.

### 3.2 `app/Queries/Tickets/IndicadoresTicket.php` (modificado)

Son los tiempos por ticket de la ficha (M7.4, RF-061). Cambios:

| Campo | Antes | Con B-27 |
|---|---|---|
| `resolucion` | instante de la propuesta cuya verificación vigente era conforme, solo con el ticket cerrado | instante de la propuesta de la **primera verificación válida**; se conserva tras una reapertura y se desplaza tras una rectificación autorizada |
| `verificacion_valida` | — | minutos hasta el instante de esa verificación (nuevo, informativo) |
| `devoluciones` | propuestas cuya última verificación fue «devuelta» | todas las decisiones «devuelta» de todos los ciclos de verificación |
| `rectificaciones` | — | rectificaciones autorizadas (nuevo) |
| `ciclos` | — | número de ciclos de resolución (nuevo) |
| `cierre_sin_intervencion` | — | la primera verificación válida recae en una propuesta sin intervención (nuevo) |
| `atencion`, `cierre`, `primera_propuesta`, `reaperturas`, `abierto` | — | sin cambios |

**Fórmulas** (minutos enteros desde `tickets.created_at`, marcas del servidor en UTC):

- `resolucion` = minutos desde el registro hasta `resoluciones_ticket.created_at` de la propuesta verificada por la primera verificación válida;
- `verificacion_valida` = minutos desde el registro hasta `verificaciones_ticket.created_at` de esa verificación;
- `null` si no hay verificación válida.

La marca de la propuesta es la que M7.4 ya usaba y se conserva. La de la verificación se informa aparte, porque la marca oficial sigue pendiente (D-11 §4).

### 3.3 Ficha del ticket

- **`TicketController::show`**: precarga `verificaciones.rectificaciones` y `reaperturas` y entrega `ciclosResolucion`.
- **`show.blade.php`**: en la sección «Tiempos registrados»:
  - muestra la primera verificación válida y las rectificaciones;
  - explica la regla y que la marca está pendiente;
  - muestra el aviso de cierre sin intervención;
  - incluye la tabla accesible «Ciclos de resolución» (`caption`, `th scope`), con origen, inicio, cierre, estado de la verificación y devoluciones.
- **Acceso:** se mantiene la autorización `view` existente. No hay rutas nuevas.

## 4. Permisos y seguridad

- **Lectura sin nuevas facultades:** no hay acciones nuevas ni rutas. La ficha conserva `TicketPolicy::view`: Operador solo en sus propios tickets o en los que atiende, asignación vigente al proceso y Administrador con lectura.
- **Consulta agregada:** no autoriza por sí misma; recibe una población que el llamador ya acotó con `visiblePara` (probado con Operador, Auditor y una persona de otra área).
- **B-22/B-30 y B-23/B-24:** sin cambios. No se exponen datos económicos ni evidencias; los ciclos solo muestran fechas y estados ya visibles en el historial.
- **Historial e idempotencia:** no hay auditoría nueva, porque no hay actos. El historial es inmutable y el cálculo no escribe (probado).

## 5. Pruebas

Archivo nuevo: `tests/Feature/Tickets/CiclosResolucionB27Test.php`, con 9 pruebas y 223 aserciones. Usa las rutas reales de M5, M7, B-19, B-20 y B-28.

1. **Ciclo ordinario con devolución.**
   - Tiempos: atención 30, resolución 180, verificación válida 240, cierre 240 y primera propuesta 120 minutos.
   - Una devolución y un ciclo, que no cuenta como resuelto mientras está abierto.
   - La vista muestra la tabla.
2. **Rectificación autorizada.**
   - Sin verificación válida mientras está pendiente.
   - La nueva verificación devuelta y la siguiente conforme la desplazan.
   - Ciclos: registro (rectificado) y rectificación (válido).
   - El reenvío de la decisión no crea otro ciclo.
   - La verificación rectificada se conserva.
3. **Rectificación rechazada:** los tiempos y los ciclos no cambian.
4. **Reapertura del solicitante.**
   - Conserva la resolución anterior y deja el cierre vigente vacío.
   - Abre el ciclo `solicitante`. Con el nuevo cierre hay dos ciclos válidos y la primera verificación válida sigue siendo la del primero.
   - Rectificar la verificación vigente no afecta a la primera.
5. **Cierre sin intervención.**
   - Queda fuera de la primera atención y cuenta para la resolución; la vista muestra el aviso.
   - Si se devuelve al trámite y se resuelve con atención, deja de ser cierre sin intervención.
   - Si se rectifica, la marca se mantiene sobre la misma propuesta.
6. **Conformidad invalidada.** Flujo M5/M7 real: derivación, recepción conforme, la orden vuelve a ejecución y `ReabrirTicketInvalidado` reabre. Resultado: ciclo `conformidad_invalidada` sin registro y primera verificación válida conservada (regla literal, sección 7).
7. **Consulta agregada.**
   - Coincide con el cálculo por ticket en seis tickets: ordinario, rectificado y reverificado, rectificado pendiente, reabierto, sin intervención y abierto.
   - Usa una sola consulta.
   - Respeta la población de Operador, Auditor y una persona ajena.
8. **Acceso.**
   - Pueden ver: Supervisor, aprobador, Auditor, Administrador (lectura), Operador responsable y solicitante.
   - No pueden: el Operador ajeno al ticket ni una persona de otra área (IDOR).
   - Revocar la asignación quita el acceso.
   - Con el proceso inactivo, el historial sigue consultable.
9. **Solo lectura y rendimiento.**
   - Calcular no modifica auditoría, verificaciones, ciclos, rectificaciones ni la versión del ticket.
   - Las consultas a ciclos, rectificaciones y verificaciones de la ficha no crecen entre uno y tres ciclos.
   - La verificación reenviada es idempotente.

Pruebas dirigidas ejecutadas:

| Suite | Pruebas | Aserciones |
|---|---|---|
| Tickets (incluye `ResolucionM74Test`, `CicloTicketB19B20Test`, B-28 e integración, sin modificar) | 110 | 1746 |
| Seguridad | 21 | 281 |
| Dashboard | 22 | 687 |
| Indicadores | 5 | 55 |
| Reportes | 47 | 3049 |
| Tendencias | 9 | 84 |

Todas sin fallos. La validación general por bloques se registra en la sección 10.

## 6. Compatibilidad con B-19, B-20 y B-28

- **Sin duplicación:** no se duplica lógica. Se leen `reaperturas_ticket`, `verificaciones_ticket.ciclo`, `VerificacionTicket::rectificada()` y `resoluciones_ticket.sin_intervencion`, y no se modifican sus acciones, políticas ni migraciones.
- **Pruebas previas:** las de las tres entregas pasan sin cambios. La aserción `reaperturas = 1` de `IntegracionCiclosB19B20B28Test` sigue siendo cierta, porque las reaperturas siguen contándose por seguimiento y las rectificaciones van aparte. Su comentario «sin cambios hasta B-27» quedó desactualizado y no se tocó, para no editar archivos ajenos a esta entrega.

## 7. Decisiones pendientes

Se mantiene la configuración conservadora. No se ratificó ningún parámetro.

1. **Marca oficial de «resolución verificada»** (D-11 §4): ¿el instante de la propuesta o el de la verificación? Se conservan ambas y se muestran por separado. Bloquea su incorporación a `IndicadoresOficiales::tickets()`, al panel, al centro de mando y a las exportaciones.
2. **Conformidad invalidada.** D-07 §4.4.8 solo excluye las verificaciones rectificadas. Una conforme reabierta por `ReabrirTicketInvalidado` (tickets con orden) sigue contando como primera válida. Hay que ratificar si esa invalidación debe equivaler a una rectificación, y si esa vía debe registrar un ciclo (pendiente ya en la integración).
3. **Período de un ticket «resuelto»** en M11 (D-11 §2.2: «resueltos por fecha de resolución»): depende del punto 1. Hoy `resueltos_verificados` sigue usando el estado vigente y `cerrado_at`.
4. **Cierre sin intervención reabierto y atendido después:** la marca de primera atención es la real, pero sigue señalado como cierre sin intervención si su primera verificación válida lo fue. Hay que ratificar su tratamiento en el indicador de primera atención.
5. **Siguen pendientes:**
   - el plazo de 168 horas de B-19;
   - las rectificaciones pendientes tras una reapertura;
   - las exclusiones adicionales de verificadores;
   - la continuidad en estructuras inactivas;
   - D-10 (avisos);
   - los parámetros SLA (B-21/B-29).
6. **Visibilidad para el Operador.** El Operador ya veía los tiempos de sus propios tickets en la ficha, y se conserva. D-11 §2.1 excluye al Operador de los indicadores oficiales, que no se tocaron.

## 8. Certificaciones Percona 8.4 pendientes

- Ejecutar `primerasVerificacionesValidas` en MySQL/Percona: `whereIn` con subconsulta `min(id)` agrupada y `NOT EXISTS` sobre rectificaciones autorizadas. Revisar planes e índices: `verificaciones_ticket (ticket_id)`, `rectificaciones_verificacion_estado_index`.
- Consistencia de la reconstrucción con lecturas concurrentes a una decisión de rectificación o reapertura (nivel de aislamiento por defecto).
- Diferencias de precisión de `created_at` (segundos) en el cálculo de minutos y en la asociación de reaperturas invalidadas por instante.

## 9. Riesgos y conflictos de integración

- **Archivos compartidos:** `TicketController::show` (precarga y variable) y `show.blade.php` (sección de tiempos). Cualquier otra entrega que toque la ficha del ticket deberá unir los cambios.
- **Cambios de significado:** `IndicadoresTicket::calcular` cambia el significado de `resolucion` y `devoluciones`. Sus únicos consumidores son la ficha y las pruebas (`rg IndicadoresTicket`).
- **Asociación de reaperturas invalidadas:** se hace por instante; un orden ambiguo de marcas iguales se resuelve con el cierre más antiguo sin reapertura.

## 10. Validación general

La validación se hizo **por bloques secuenciales, no en una única ejecución de la suite**. Se usó una sola instancia de PHPUnit a la vez, sobre una copia espejo de `SIGO-b27` con SQLite `:memory:` y sin cargar `.env`.

- **Inventario:** 188 archivos de prueba en 16 bloques, cada uno ejecutado exactamente una vez (0 sin asignar, 0 duplicados).
- **JUnit:** 16 informes, uno por bloque. Totales: **1894 pruebas, 30 007 aserciones; 0 fallos, 0 errores, 0 omitidas y 0 advertencias**. Los 16 bloques terminaron con código 0.
- **Comprobaciones estáticas:**
  - `php -l` sin errores en los archivos PHP cambiados;
  - `vendor/bin/pint --test` correcto (Pint solo reordenó el `use` añadido en `TicketController`);
  - `git diff --check` limpio;
  - compilación Blade de `tickets/show` sin errores de sintaxis.
- **Vite:** no se ejecutó. No cambiaron CSS ni JS, y la tabla usa clases Tailwind ya presentes en otras vistas.
