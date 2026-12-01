# Avance B-22 y B-30: facultades operativas del Administrador

**Rama:** `feature/sigo-11-b22-b30` (worktree `SIGO-b22-b30`), creada desde `903cf077ee24c7f9de81573d880aaea3561c4bc8`. Sin
commits, sin migraciones y sin cambios en otros worktrees.

**Fuentes:**

- `AUDITORIA_B19_B31_ETAPA_A.md` (filas B-22 y B-30 y hallazgos);
- `CIERRE_FUNCIONAL_SIGO_1_1.md` (filas 117 y 125 y §3.3);
- `DECISIONES_D01_D02_D09.md` §2.4 (A-03);
- `DECISIONES_D04_D05_D07.md` §4.4.1;
- `DECISIONES_D06_D12.md` §3.4, §4, §5 y §8;
- `AVANCE_B17_D12.md`.

## 1. Alcance según la auditoría

| Brecha | Requisito exacto | Criterio de aceptación |
|---|---|---|
| B-22 | Triage sin Administrador: «retirar capacidad operativa en Policy, Action y rutas, conservar lectura» (D-07 §4.4.1: «el Administrador pierde por su rol las facultades de clasificar y asignar tickets») | Administrador rechazado; Supervisor del proceso aceptado |
| B-30 | Facultades operativas indebidas del Administrador en **M5 y M6**: «inventario de facultades y retirada selectiva sin quitar administración legítima»; la definición de planes «requiere decisión expresa antes de retirarla» (§3.3) | El Administrador no ejecuta decisiones operativas por su rol, ni por URL directa ni mediante acciones internas |

**Discrepancia de alcance (registrada, no resuelta por interpretación):**

- El encargo describe B-30 como las facultades del Administrador en **M9**. La auditoría y la matriz la limitan a **M5 y M6**.
- En la matriz, la retirada en M9 figura en **B-17**, y `AVANCE_B17_D12.md` la condiciona a ratificar D-12 §3.4.
- Sin embargo, D-02 §2.4 (A-03, resuelta) ya prohíbe al Administrador, por su rol en M9, «registrar movimientos operativos, aprobar préstamos o declarar pérdidas».

Por eso se aplicó en M9 solo lo que D-02 §2.4 ya decide. La distribución pendiente de §3.4 (alta y edición del recurso por el Supervisor) no se tocó.

## 2. Matriz de requisitos (elaborada antes de modificar código)

| Req. | Conducta incorrecta | Permiso o validación | Acción y ruta | Esperado | Prueba |
|---|---|---|---|---|---|
| B-22 | El Administrador clasifica, asigna, deriva, vincula y observa | `Rol::permite('tickets.gestionar'/'tickets.supervisar')`, `TicketPolicy::gestiona` | `ClasificarTicket`, `AsignarTicket`, `DerivarTicketCorrectivo`, `VincularTicketProyecto`, `VincularTicketOrden`, `RegistrarSeguimientoTicket`; `tickets.clasificar`, `tickets.asignar`, `tickets.derivar-correctivo`, `tickets.proyecto.*`, `tickets.seguimientos.store` | 403 o `AuthorizationException`, sin efectos ni auditoría; lectura conservada | `TriageSinAdministradorB22Test` |
| B-30 M5 | El Administrador crea, edita, cambia el estado (cancela, finaliza), solicita autorización o recepción y gestiona actividades, tareas, notas y evidencias | `operaciones.gestionar`, `actividades.gestionar`, `OperacionPolicy::create/gestiona`, `ActividadPolicy::create/gestiona`, bypass en `VerificarResponsablesOperacion` | `CrearOperacion`, `ActualizarOperacion`, `CambiarEstadoOperacion`, `SolicitarAutorizacion`, `SolicitarRecepcion`, `CrearActividad`, `ActualizarActividad`, `CambiarEstadoActividad`, `GestionarTarea`, `RegistrarSeguimientoActividad`; `operaciones.*`, `actividades.*` | Solo el Supervisor del área con acceso al proceso; el Administrador consulta y ve el historial | `FacultadesOperativasAdministradorB30Test` (M5) |
| B-30 M6 | El Administrador omite ocurrencias (decide que no se ejecute un mantenimiento) | `PlanMantenimientoPolicy::update` usado por `OmitirOcurrencia` | `planes.ocurrencias.omitir` | Solo el Supervisor del proceso; la definición del plan se conserva (§3.3) | `OmitirOcurrenciaSinAdministradorB30Test` |
| D-02 §2.4 en M9 | El Administrador reserva, entrega, devuelve, libera, cancela, inactiva y cambia la disponibilidad | `RecursoPolicy::gestiona` (Administrador global), `ReservaPolicy` | `CrearReserva`, `CambiarEstadoReserva`, `InactivarRecurso`, `ActualizarRecurso` (estado); `recursos.reservas.*`, `recursos.inactivar`, `recursos.update` | Solo el Supervisor del área custodia; el Administrador conserva el alta, los datos descriptivos, la custodia y el historial | `FacultadesOperativasAdministradorB30Test` (M9) |

## 3. Bypasses confirmados (reproducidos antes de corregir)

Cada caso se reprodujo con una prueba que falló antes de la corrección:

| Prueba | Fallos antes |
|---|---|
| `TriageSinAdministradorB22Test` | 3 de 4 |
| `FacultadesOperativasAdministradorB30Test` | 6 de 8 |
| `OmitirOcurrenciaSinAdministradorB30Test` | 1 de 2 |

Las pruebas restantes cubren protecciones ya existentes que deben conservarse (supervisor ajeno, revocación, cuenta inactiva).

1. **B-22.** El Administrador:
   - clasificaba y asignaba por ruta directa y llamando a la acción;
   - derivaba correctivos;
   - registraba observaciones de supervisión en procesos activos.
2. **M5.** El Administrador:
   - creaba órdenes (`CrearOperacion` no autorizaba y `VerificarResponsablesOperacion` lo exceptuaba por rol);
   - editaba y cambiaba estados;
   - solicitaba autorizaciones y recepciones;
   - creaba e iniciaba actividades y añadía notas.
3. **M6.** El Administrador omitía ocurrencias vencidas.
4. **M9.** El Administrador:
   - reservaba, entregaba, devolvía, liberaba y cancelaba;
   - inactivaba recursos y cambiaba su disponibilidad;
   - podía reutilizar el token de un movimiento histórico propio: la acción lo devolvía como si estuviera autorizado.
5. **Hallazgo adicional:** `CrearOperacion` no comprobaba que la cuenta estuviera activa. Una petición preparada por un Supervisor desactivado creaba la orden. Ahora se reautoriza dentro de la transacción.

## 4. Correcciones

- **`Rol::permite`** (`app/Enums/Rol.php`):
  - `tickets.gestionar`, `tickets.supervisar`, `operaciones.gestionar` y `actividades.gestionar` pasan a ser solo del Supervisor;
  - `recursos.gestionar` y `mantenimiento.gestionar` conservan al Administrador para la administración no operativa (comentado en el código).
- **`TicketPolicy::gestiona`:** solo el Supervisor que supervisa el área del proceso y tiene asignación vigente. `view` no cambia.
- **`OperacionPolicy`** (compartido):
  - cambian solo `create`, `verHistorial` y `gestiona`;
  - `verHistorial` conserva la lectura del Administrador de forma explícita, con el mismo resultado que antes;
  - no se tocan las habilidades económicas (B-23/B-24).
- **`ActividadPolicy`:** `create` sin orden y `gestiona` solo para el Supervisor; `verHistorial` conserva al Administrador.
- **`VerificarResponsablesOperacion::verificar`:** sin excepción por rol. Exige un Supervisor activo a cargo del área, con filas bloqueadas.
- **`CrearOperacion`:** `Gate::authorize('create', Operacion::class)` dentro de la transacción. Afecta también a `CrearProyecto` y `RegistrarMantenimientoCorrectivo`, que la usan.
- **`PlanMantenimientoPolicy::omitirOcurrencia`** (nueva habilidad):
  - solo el Supervisor (`gestionaProceso`);
  - la usan `OmitirOcurrencia` (con el plan bloqueado), `OmitirOcurrenciaSolicitud` y la vista `mantenimiento/planes/show.blade.php` (columna y formulario);
  - `update` y `cambiarEstado` no cambian.
- **`RecursoPolicy`:**
  - `gestiona` es solo del Supervisor del área custodia con acceso al proceso. La usan reservar, entregar, devolver, liberar, cancelar, inactivar y el reintento idempotente.
  - El nuevo `administra()` privado (Administrador o Supervisor gestor) alimenta `update` y `verHistorial`.
  - `create` no cambia.
- **`ActualizarRecurso`:** un cambio de `estado` (disponibilidad) exige `gestiona` con el recurso bloqueado. Para el Administrador responde con un error de validación en `estado`; los demás datos y el área custodia siguen editables.
- **Bloques de documentación:** `ReservaPolicy`, `OmitirOcurrenciaSolicitud`.

Todas las Policies se evalúan de nuevo en cada petición y, en las acciones, sobre filas bloqueadas. Por eso, revocar la asignación al proceso, la supervisión del área o la cuenta surte efecto inmediato, incluso con formularios preparados o sesiones abiertas.

## 5. Matriz de permisos antes y después

| Acto | Admin antes | Admin después | Supervisor | Operador | Auditor |
|---|---|---|---|---|---|
| Consultar tickets, órdenes, actividades, recursos y planes | Sí | Sí | Alcance | Alcance | Procesos asignados |
| Clasificar, asignar, derivar o vincular tickets; observación de supervisión | Sí | **No** | Proceso con área a cargo | No | No |
| Crear, editar, cambiar estado, solicitar autorización o recepción de órdenes | Sí | **No** | Área a cargo y proceso | No | No |
| Gestionar actividades, tareas, notas y evidencias | Sí | **No** | Área a cargo y proceso | Sus actividades (ejecución) | No |
| Historial de órdenes, actividades, recursos y planes | Sí | Sí (consulta) | Gestión | No | Procesos asignados |
| Definir, editar, activar o suspender planes | Sí | Sí (**pendiente de decisión expresa**, §3.3) | Proceso con área a cargo | No | No |
| Omitir ocurrencias | Sí | **No** | Proceso con área a cargo | No | No |
| Registrar recursos y editar sus datos o el área custodia | Sí | Sí (**D-12 §3.4 pendiente**) | Área a cargo | No | No |
| Cambiar la disponibilidad o inactivar recursos | Sí | **No** | Área custodia | No | No |
| Reservar, entregar, devolver, liberar o cancelar | Sí | **No** | Área custodia y proceso | No | No |
| Solicitar, aprobar, entregar o devolver préstamos B-17 | No | No | Solo solicitud (B-17) | No | No |

Sin cambios en las decisiones técnicas, económicas ni contractuales: autorizar, recibir, conformidad, intervención, presupuestos, gastos, pagos, cierres, contratos y proveedores.

## 6. Consecuencias y residuos documentados

- **M8 (fuera de B-30, sin modificar `ProyectoPolicy`; verificado en la revisión final con `ProyectosM81Test::test_b30_…`):**

  | Acto del Administrador | Antes | Ahora | Motivo técnico |
  |---|---|---|---|
  | Registrar proyecto (`proyectos.create`/`store`, `CrearProyecto`) | Sí | **No** (403 y `AuthorizationException`, sin orden ni proyecto huérfanos) | `ProyectoPolicy::create` exige `create` de la orden central; `CrearProyecto` invoca `CrearOperacion` |
  | Editar nombre, objetivo o período del proyecto en borrador | Sí | **No** (403, sin versión nueva) | Esos datos viven en la orden; `ActualizarProyecto` → `ActualizarOperacion::ejecutarDesdeProyecto` reautoriza `update` de la orden |
  | Editar alcance, modalidad o coordinador en borrador | Sí | Sí (versión N+1) | Datos propios de la ficha; `ProyectoPolicy::update` sin cambios |
  | Planificar hitos, entregables y asignaciones en borrador | Sí | Sí | `ProyectoPolicy::planificar` sin cambios |
  | Consultar e historial | Sí | Sí | Sin cambios |

  - La matriz M8.1 de `ProyectoPolicy` es provisional y declara que el Administrador «registra y edita proyectos». La auditoría B-30 no acredita retirarle esa facultad.
  - Registrar un proyecto es crear trabajo, no configurar: la orden central nace en borrador en un proceso y área concretos.
  - Hay una incoherencia: `ProyectoPolicy::update` sigue permitiendo al Administrador abrir la edición, pero el envío con nombre o fechas cambiados se rechaza. Queda documentada, no resuelta.
  - No se restauró el permiso operativo del Administrador.
  - Los Supervisores mantienen todas sus responsabilidades M8: registrar en procesos asignados de sus áreas a cargo, editar y planificar los proyectos de sus áreas. Así lo prueban las 50 pruebas de `ProyectosM81Test` y el resto de `tests/Feature/Proyectos`.
  - **Pregunta para la decisión institucional:** ¿el alta de proyectos y la edición de sus datos de orden son una función administrativa legítima del Administrador? Si lo son, habría que decidir si se ejerce mediante una facultad expresa distinta de `operaciones.gestionar`. Si no, conviene alinear `ProyectoPolicy` (`update` y `planificar`) con esa retirada.
- **Comentarios en `routes/web.php`:** los de M6.1 y M9 aún describen al Administrador como gestor. No se editó el archivo transversal; las Policies son la fuente de verdad.
- **Formulario de edición de recursos:** el Administrador sigue viendo el selector de estado. El servidor rechaza el cambio con un mensaje explicativo; ocultarlo es mejora de interfaz, no de seguridad.
- **Controladores:** `OperacionController` y `ActividadController` conservan una rama `rolDefinido() !== Administrador` al preparar las áreas del formulario. Es inalcanzable para el Administrador, porque `create` y `update` lo rechazan antes.

- **M6, mapa de facultades verificado en el código (revisión final):**

  | Fase | Quién hoy | Fuente | Estado |
  |---|---|---|---|
  | Definir y editar el plan (`GuardarPlanMantenimiento`) | Administrador o Supervisor del proceso y área | `PlanMantenimientoPolicy::create`/`update` | **Pendiente de decisión** (CIERRE §3.3: «requiere decisión expresa antes de retirarla»). Sin cambios |
  | Activar o suspender el plan (`CambiarEstadoPlan`) | Administrador o Supervisor del proceso y área | `cambiarEstado` | **Pendiente de decisión.** Sin cambios |
  | Preparación por uso: aprobar la lectura de referencia (`AprobarReferenciaUso`) | Solo el Supervisor del proceso | D-08 §3.2, `FacultadesMedicion::supervisorDelProceso` | Ya excluía al Administrador. Sin cambios |
  | Generar ocurrencias y órdenes preventivas en borrador | Programador automático (`sigo:programar-mantenimiento`) | `ProgramarMantenimiento`, `GenerarOcurrencia` | No es facultad de una persona. Sin cambios |
  | Omitir una ocurrencia (`OmitirOcurrencia`) | Solo el Supervisor del proceso y área | `omitirOcurrencia` (nuevo) | **Retirada al Administrador** (D-02 §2.4: no decide actuaciones de mantenimiento) |
  | Registrar un correctivo (`RegistrarMantenimientoCorrectivo`) | Supervisor del área (crea una orden M5) | `create` de órdenes | **Retirada al Administrador** como consecuencia de M5 |
  | Ejecutar la intervención técnica (`GuardarIntervencion`) | Operador responsable de una actividad de la orden en ejecución | `OperacionPolicy::participaEnIntervencion` | Ya excluía al Administrador. Sin cambios |
  | Recepción y cierre del ciclo de uso (`DecidirRecepcion` → `CerrarCicloUso`) | Designado de recepción M5 | B-11/M5.4 | Sin cambios |

- **M9, administración del catálogo frente a movimientos (revisión final):**
  - `RecursoPolicy::administra()` permite al Administrador dar de alta, editar los datos descriptivos, cambiar el área custodia y ver el historial.
  - Movimientos que pasan por `gestiona`/`reservar`, ahora solo del Supervisor del área custodia con el proceso al alcance: reservar, entregar, devolver, cancelar, liberar e inactivar.
  - `ActualizarRecurso` impide además que la edición administrativa cambie la disponibilidad (`estado`).
  - Pruebas que lo acreditan: `FacultadesOperativasAdministradorB30Test`, `MotorReservasM92Test`, `EntregaDevolucionM93Test`, `ReservasRecursosTest` y `CatalogoRecursosM91Test`. Este último prueba que el Administrador administra recursos de cualquier área y que la supervisora no opera sobre un recurso inactivo.
  - B-17 sigue sin rutas de aprobación de préstamos. La reserva ordinaria entre procesos y la entrega de una reserva cruzada heredada se rechazan aunque actúe la supervisora custodia con ambos procesos asignados (`PrestamoEntreProcesosB17Test`).

## 7. Decisiones pendientes (no inventadas)

- Definición, activación y suspensión de planes M6 por el Administrador: ¿configuración legítima u operativa? (§3.3).
- D-12 §3.4 y §8:
  - distribución de funciones en M9 (alta y edición del recurso por el Supervisor o designado);
  - aprobador de préstamos y designaciones excepcionales.
- Préstamos B-17: aprobación, entrega y devolución siguen bloqueadas; no se decidió quién aprueba préstamos entre áreas.
- Facultades del Administrador en M8: el alta de proyectos y la edición de sus datos de orden quedaron bloqueadas como efecto de B-30. Hay que decidir si se ratifica esa retirada, y entonces alinear `update` y `planificar` de `ProyectoPolicy`, o si se le reconoce como función administrativa mediante una facultad expresa (§6).
- D-21, D-23 y D-25 siguen sin ratificar; no se tocaron.

## 8. Pruebas

Las pruebas de reproducción están en `tests/Feature/Seguridad/` (3 archivos, 14 pruebas, 154 aserciones). Se escribieron antes de corregir: 10 de las 14 fallaban sobre la base `903cf07`.

| Archivo | Cubre |
|---|---|
| `TriageSinAdministradorB22Test.php` | Clasificar, asignar, derivar y observar por HTTP y por acción directa. Además: lectura conservada; Supervisor del proceso aceptado; rechazo del Supervisor de otra área, de la asignación revocada, de la cuenta inactiva, del proceso inactivo, del Operador y del Auditor. |
| `FacultadesOperativasAdministradorB30Test.php` | M5: crear, editar, cambiar estado, solicitar autorización y recepción, actividades, `CrearOperacion` directa; el Operador ejecuta pero no decide. M9: reservar, entregar, cancelar, devolver, liberar; reenvío del token de un movimiento histórico; inactivar y cambiar disponibilidad. Administración legítima conservada: datos descriptivos, área custodia, alta e historial. Designaciones económicas vigente, revocada y vencida, que no habilitan M9. Retirada inmediata al quitar la supervisión. Préstamos B-17 sin rutas de aprobación. |
| `OmitirOcurrenciaSinAdministradorB30Test.php` | M6: el Administrador conserva la definición, edición y activación del plan (pendiente de decisión), pero no omite ocurrencias por HTTP ni por acción. Supervisor de otra área, Operador y Supervisor revocado rechazados. |

### Pruebas anteriores actualizadas

Codificaban la facultad operativa del Administrador que esta ronda retira. En cada una se conservó la intención original, cambiando el actor por el Supervisor del área (o por otra supervisora o un custodio Supervisor cuando el escenario exige una segunda cuenta). Donde el objeto de la prueba era el Administrador, se afirma el 403 y la ausencia de cambios. No se restauró ningún permiso del Administrador.

| Directorio | Archivos | Ajuste |
|---|---|---|
| `Tickets` | `DerivacionM73Test`, `SeguimientoM72Test` | Administrador → 403 en la derivación, la actuación y la observación; el Supervisor las realiza. |
| `Operaciones` | `GestionOperacionesTest`, `CicloDeVidaOperacionTest`, `RecorridoValidacionM3Test`, `IntegridadAreasOperacionesTest` | Alta, edición y finalización por la supervisora; Administrador → 403. |
| `Actividades` | `GestionActividadesTest`, `IntegracionOperacionesTest` | Alta y finalización por la supervisora; Administrador → 403. |
| `Mantenimiento` | `CorrectivosTest` | El correctivo lo registra el Supervisor del área; Administrador → 403 sin órdenes. |
| `Proyectos` | `ProyectosM81Test` | La edición de la orden planificada la hace la supervisora; Administrador → 403. Nueva prueba `test_b30_…` que acredita el efecto exacto en M8 (§6). |
| `Ordenes` | `CreacionOrdenesTest`, `OrdenesTrabajoTest`, `AutorizacionOrdenesTest` | Validaciones con la supervisora. El token ajeno lo reenvía otra supervisora. Iniciar sin aprobación: Administrador → 403. |
| `Recursos` | `CatalogoRecursosM91Test`, `CancelacionReservasM94Test`, `EntregaDevolucionM93Test`, `IntegracionReservasOperacionesTest`, `MotorReservasM92Test`, `PrestamoEntreProcesosB17Test`, `PrivacidadReservasOrdenM94Test`, `ReservasHeredadasM91Test`, `ReservasRecursosTest` | Reservar, entregar, devolver, inactivar y cambiar disponibilidad: Supervisor del área custodia; Administrador → 403. Privacidad M9.4: custodio Supervisor con el proceso reservado asignado. B-17: la supervisora con el proceso origen asignado sigue rechazada por la aprobación independiente pendiente. El traslado de área custodia lo sigue haciendo el Administrador (administración del registro). En la revisión final, `CatalogoRecursosM91Test` recupera la verificación de que un recurso inactivo no se reserva ni se reinactiva: la comprueba con la supervisora custodia, porque el 403 del Administrador ya se explica por su rol. |
| `Unit` | `RolTest` | La matriz del enum: `operaciones.gestionar`, `actividades.gestionar`, `tickets.gestionar` y `tickets.supervisar` son solo del Supervisor. |

## 9. Resultados

Todas las ejecuciones usaron `C:\php84\php.exe` y SQLite `:memory:`, en la copia aislada de pruebas, sin archivos de entorno.

- **Directorios afectados, tras los ajustes:** todos en verde.

  | Directorio | Pruebas | Aserciones |
  |---|---|---|
  | `Seguridad` | 14 | 154 |
  | `Tickets` | 57 | 845 |
  | `Operaciones` | 59 | 492 |
  | `Actividades` | 79 | 679 |
  | `Recursos` | 236 | 1787 |
  | `Mantenimiento` | 79 | 1282 |
  | `Proyectos` | 158 | 2188 |
  | `Ordenes` | 77 | 1459 |

- **Regresión completa inicial:** 1828 pruebas y 28 869 aserciones, con 3 fallas, todas en `tests/Unit/RolTest.php`. Ese test codificaba la matriz anterior del enum. Se actualizó y se volvió a ejecutar `tests/Unit` (68 pruebas, 362 aserciones), además de `Seguridad` y `Ordenes`: OK.
- **Revisión final:** se añadió `ProyectosM81Test::test_b30_…` (M8) y se reforzó `CatalogoRecursosM91Test`. Las suites tocadas pasan: `ProyectosM81Test` (50 pruebas, 476 aserciones), `CatalogoRecursosM91Test` (30 pruebas, 240 aserciones) y `ReservasHeredadasM91Test` (9 pruebas, 122 aserciones).
- **Regresión monolítica final:** interrumpida por falta de memoria física del sistema en 732 de 1829 pruebas, sin fallos hasta ese punto. No se repitió de forma monolítica.
- **Validación final por bloques: completa y en verde.** Se usó este método en lugar de una ejecución monolítica:
  - 16 bloques secuenciales, con un único proceso de PHPUnit a la vez.
  - PHP 8.4 y SQLite `:memory:`.
  - `memory_limit` sin cambios (256 MB de `phpunit.xml`).
  - Antes de cada bloque se comprobó la RAM libre (mínimo 700 MB) y la ausencia de otro PHPUnit activo.
  - Cada bloque se ejecutó con su propia configuración, generada a partir de `phpunit.xml` con la lista explícita de archivos.
  - Inventario: 180 archivos `*Test.php` de `tests/Unit` y `tests/Feature`, cada uno asignado a exactamente un bloque. Los informes JUnit acreditan que se ejecutaron los 180.

  | Bloque | Archivos | Pruebas | Aserciones |
  |---|---|---|---|
  | B01 Unit | 9 | 68 | 362 |
  | B02 Feature (raíz) | 12 | 44 | 525 |
  | B03 Actividades, Activos, Areas | 17 | 147 | 1433 |
  | B04 Calendario a Despacho | 18 | 171 | 2401 |
  | B05 Módulos menores | 11 | 90 | 1118 |
  | B06 Mantenimiento, Notificaciones | 7 | 95 | 1417 |
  | B07 Operaciones | 7 | 59 | 492 |
  | B08 Ordenes | 11 | 77 | 1459 |
  | B09 Presupuestos 1 | 12 | 255 | 5263 |
  | B10 Presupuestos 2 | 13 | 130 | 2773 |
  | B11 Presupuestos 3 | 12 | 136 | 3289 |
  | B12 Proyectos | 11 | 159 | 2199 |
  | B13 Recursos 1 | 9 | 179 | 1291 |
  | B14 Recursos 2 | 8 | 57 | 500 |
  | B15 Reportes, Seguridad, Tickets | 19 | 118 | 4053 |
  | B16 Usuarios | 4 | 44 | 337 |
  | **Total** | **180** | **1829** | **28 912** |

  En los 16 bloques hubo 0 fallos, 0 errores, 0 omisiones y 0 advertencias. Se ejecutaron con `--display-warnings`, `--display-skipped`, `--display-deprecations` y `--display-notices`, y ninguna salida contiene avisos. La copia de pruebas coincidía archivo por archivo con el worktree (`app`, `tests`, `routes`, `database`, `config`, `bootstrap` y `resources/views`).
- **Lo que no garantiza este método:** no detecta interferencias entre pruebas de bloques distintos dentro de un mismo proceso. Cada prueba usa `RefreshDatabase` sobre SQLite `:memory:`.
- **Comprobaciones estáticas:**
  - `php -l`: sin errores en los 38 archivos PHP cambiados o nuevos.
  - Pint `--test` sobre esos archivos: pasa, tras añadir una línea en blanco en una prueba nueva.
  - `git diff --check`: limpio.
  - Compilación Blade de `mantenimiento/planes/show.blade.php` y `php -l` del resultado: sin errores.
  - Vite no se ejecutó, porque no cambió CSS ni JS.
- **Migraciones:** ninguna.
- **Archivos compartidos:**
  - Cambió `OperacionPolicy`: `create`, `verHistorial` y `gestiona` sin la rama del Administrador; los métodos económicos no se tocaron.
  - Cambió `Rol.php`.
  - `RegistrarAuditoria` y `routes/web.php` no se modificaron.
