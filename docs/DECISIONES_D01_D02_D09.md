# Decisiones D-01, D-02 y D-09 — propuesta funcional consolidada (SIGO 1.1)

**Estado:** acordadas funcionalmente con el usuario; **pendientes de ratificación formal** por el asesor. No
autorizan desarrollo, migraciones ni cambios sobre datos: cada fase de implementación requiere autorización
separada (`REQUERIMIENTOS_SIGO.md` §7). Amplían, sin sustituirlas, las decisiones D-01 y D-02 confirmadas para F1.1
(un área opcional por proceso, un nivel de subáreas, acceso por asignación explícita en `proceso_usuario`, sin
herencia y sin alcance global del Auditor).

## 1. D-01 — Inactivación de áreas, procesos y subáreas

### 1.1 Reglas

| Estructura o elemento | Comportamiento |
|---|---|
| Área | Se mantiene el bloqueo actual: no se inactiva con integrantes activos u órdenes no terminales. |
| Proceso | Puede inactivarse conservando el trabajo existente y su historial. |
| Subárea | Puede inactivarse conservando el historial y las relaciones anteriores. |
| Órdenes abiertas | Pueden finalizarse con los controles y permisos correspondientes. |
| Nuevas operaciones | No se pueden seleccionar estructuras inactivas (órdenes, planes, reservas, activos, reglas de catálogo). |
| Planes preventivos | Se detiene la generación mientras alguna referencia necesaria esté inactiva (**modificación expresa de D-01**, §1.3). |
| Reservas existentes | Pueden completar entregas y devoluciones; no se crean reservas nuevas sobre estructuras inactivas. |
| Reactivación | Restablece la operación sin generar automáticamente ocurrencias de fechas pasadas. |

### 1.2 Sin bloqueo circular

Las personas autorizadas conservan la posibilidad de cerrar correctamente el trabajo anterior aunque el proceso o la
subárea estén inactivos: recepción, conformidad, conciliación, cierre financiero, devoluciones y finalización. La
inactivación no puede impedir completar una operación que ya existía.

Esto no permite crear trabajo nuevo ni extender designaciones: solo se completan actos sobre operaciones que ya
existían antes de la inactivación.

### 1.3 Modificación expresa de una decisión confirmada (C-01)

D-01, confirmada para F1.1, establece que inactivar «no altera trabajo anterior **ni pausa planes**». Esa frase se
redactó antes de que existieran planes ejecutables (M6). Esta propuesta la **sustituye** por: «se detiene la
generación de ocurrencias mientras existan referencias inactivas; al reactivar no se generan ocurrencias de fechas
pasadas». Coincide con el comportamiento implementado en M6.2 (ocurrencia `bloqueada` cuando una referencia deja de
estar vigente). Al modificar una decisión confirmada, requiere **nueva ratificación** expresa. «No altera trabajo
anterior» se mantiene.

## 2. D-02 — Accesos y alcance

### 2.1 Criterio común de alcance

- Un único criterio por entidad, compartido por la Policy (consulta individual) y su `scopeVisiblePara`
  (listados). Sin excepciones propias por módulo.
- Se aplica igual a listados, fichas, URL directas, búsquedas, contadores, descargas e informes PDF/XLSX. Ocultar un
  registro en pantalla y permitir descargarlo por URL es un defecto.

### 2.2 Auditor

| Entidad | Regla |
|---|---|
| Órdenes (`OperacionPolicy`, `Operacion::scopeVisiblePara`) | Solo órdenes de procesos asignados. |
| Actividades (`ActividadPolicy`) | Solo actividades de órdenes accesibles. |
| Proyectos (`ProyectoPolicy`) | Solo proyectos cuya orden pertenece a procesos asignados. |
| Recursos (`RecursoPolicy`) | Recursos de procesos asignados; recursos sin proceso solo a través de reservas vinculadas a órdenes accesibles (`DECISIONES_D06_D12.md` §3.3). |
| Áreas (`AreaPolicy`) | Solo información estructural mínima de las áreas vinculadas a sus procesos asignados. Ver un área no da acceso a sus órdenes, recursos ni proyectos. |
| Órdenes sin proceso | No visibles para el Auditor (§3). |
| Información económica (C-03) | Presupuestos, compromisos, gastos, pagos, conciliaciones y documentos económicos de sus procesos asignados, solo lectura, con descargas registradas. Sin visibilidad económica global por tener el rol. |

El Auditor nunca escribe ni decide. Una designación excepcional otorgada a otro usuario no amplía el alcance del
Auditor.

### 2.3 Designaciones excepcionales (D-04, D-06, D-12)

- Dan acceso **exclusivamente al acto autorizado** sobre las operaciones de su ámbito y durante su vigencia.
- No convierten al Supervisor en integrante del proceso ajeno: no crean filas en `proceso_usuario` ni dan
  visibilidad de listados del proceso o del área.
- La revocación o el vencimiento impiden nuevas decisiones y conservan el historial de las decisiones legítimas
  anteriores.

### 2.4 Administrador en todos los módulos (A-03)

El principio «administra, pero no decide sobre el negocio» es transversal a M1–M11.

| Módulo | Lo que el Administrador no puede hacer por su rol |
|---|---|
| M5 — Operaciones | Autorizar, ejecutar, dar conformidad o finalizar órdenes. |
| M6 — Mantenimiento | Ejecutar intervenciones o decidir actuaciones de mantenimiento. |
| M7 — Incidencias | Clasificar, resolver o verificar tickets y decidir derivaciones operativas. |
| M8 — Proyectos | Formalizar contratos o decidir conformidades. |
| M9 — Recursos | Registrar movimientos operativos, aprobar préstamos o declarar pérdidas. |
| M10 — Finanzas | Preparar, aprobar, confirmar o cerrar movimientos económicos. |

Conserva la administración de usuarios, procesos, estructura, catálogos y las designaciones que expresamente le
correspondan. Las Policies deben distinguir la configuración del sistema de las acciones operativas, sin eliminar
permisos administrativos legítimos.

**Consulta económica del Administrador (A-04, política restrictiva):**

| Función | Permiso del Administrador |
|---|---|
| Administrar usuarios, estructura y designaciones | Permitido |
| Consultar asignaciones y revocaciones | Permitido |
| Consultar estados y recuentos financieros sin datos sensibles | Permitido |
| Consultar importes, presupuestos, gastos o pagos detallados | No permitido por su rol |
| Descargar comprobantes y documentos económicos | No permitido |
| Consultar datos bancarios | No permitido |
| Preparar, aprobar, confirmar o cerrar movimientos económicos | No permitido |
| Exportaciones económicas | No autorizadas por su rol |

- **Panel operativo:** solo información agregada (p. ej., «3 cierres financieros pendientes»), sin importes,
  proveedores, comprobantes ni datos que permitan reconstruir información económica restringida.
- **Bitácora:** revisa la administración de designaciones y los eventos técnicos autorizados. Los importes y demás
  campos económicos de un evento se ocultan en las consultas administrativas; el registro original permanece íntegro
  para los usuarios autorizados.
- **Aplicación:** retirar `presupuestos.consultar` y `presupuestos.gestionar` del Administrador no basta por sí
  solo; hay que revisar Policies, Actions, consultas, paneles, exportaciones y accesos directos.
- No existe una facultad de supervisión económica global en SIGO 1.1. Si la institución la necesita, debe definirse
  expresamente como designación, no como permiso de un rol.

### 2.5 Matriz de permisos de consulta (alcance)

| Rol o facultad | Órdenes y actividades | Proyectos | Recursos | Áreas | Órdenes sin proceso |
|---|---|---|---|---|---|
| Administrador | Administración de la estructura y las designaciones; sin decisiones operativas (§2.4); sin detalle económico, solo estados y recuentos (A-04) | Ídem | Ídem | Todas (gestiona el catálogo) | Visibles para administración y regularización |
| Supervisor | Áreas a cargo u órdenes que supervisa, y siempre con el proceso asignado | Según su relación con el proyecto y el proceso asignado | Área custodia con proceso asignado | Las que supervisa | Según área a cargo (regla actual) |
| Operador | Actividades de las que es o fue responsable y sus órdenes | Coordinador o ejecutor interno, con proceso asignado | Recursos vinculados a sus actividades | No aplica | Solo por sus actividades |
| Auditor | Procesos asignados | Procesos asignados | Procesos asignados; sin proceso solo vía reservas accesibles | Estructura mínima de áreas de sus procesos | No visibles |
| Designación excepcional | Solo el acto autorizado en su ámbito y vigencia | Ídem | Ídem | Sin visibilidad adicional | Sin visibilidad adicional |

La matriz describe el alcance de consulta; las facultades de escritura y decisión siguen los documentos de
D-04/D-05/D-07, D-06/D-12 y la arquitectura vigente.

## 3. Regularización de órdenes históricas sin proceso

| Situación | Regla |
|---|---|
| Orden con proceso asignado | Visible únicamente para Auditores asignados a ese proceso. |
| Orden sin proceso | No visible para el Auditor. Sigue existiendo y conserva su historial. |
| Orden antigua con correspondencia verificable | Puede regularizarse mediante el procedimiento controlado. |
| Orden sin correspondencia comprobada | Conserva su historial y permanece fuera del alcance del Auditor. |

### 3.1 Criterios del procedimiento

1. **Sin asignación automática.** No se asigna un proceso por coincidencia de nombres, áreas o usuarios.
2. **Evidencia.** Cada correspondencia se respalda con evidencia documentada (p. ej., expediente, plan o activo que
   pertenezca de forma comprobable al proceso).
3. **Validación.** La aprueba un responsable autorizado del proceso de destino, distinto de quien la propone.
4. **Coherencia.** El proceso debe ser compatible con el área, la subárea y el activo de la orden.
5. **Auditoría.** Queda registrado quién propuso, quién validó, cuándo, con qué evidencia y el valor anterior.
6. **Sin reescritura.** No cambia autores, fechas ni actuaciones históricas; solo añade la vinculación.
7. **Reversible solo por el mismo procedimiento**, con motivo y auditoría.

## 4. D-09 — QR y movilidad

### 4.1 Alcance de SIGO 1.1

| Elemento | Regla |
|---|---|
| Contenido del QR | Identificador opaco del activo o recurso; sin información personal, credenciales ni datos operativos. |
| Flujo | Escanear → iniciar sesión (obligatorio) → ficha autorizada. |
| Permisos | Se verifican al abrir la ficha. El QR identifica; nunca sustituye los permisos de SIGO. |
| Identificador desconocido o ajeno | Respuesta indistinguible; no revela si el identificador existe. |
| Invalidación | El identificador puede invalidarse y regenerarse, con auditoría; uno invalidado deja de resolver. |
| Alternativa manual | Código (TAG) introducido a mano con el mismo resultado y las mismas comprobaciones que el QR (RF-108). |
| Cámara denegada o no disponible | Se ofrece la alternativa manual sin bloquear el flujo (RF-108). |
| Movilidad | Aplicación web existente adaptable al celular, con conexión. |
| Datos locales | Sin almacenamiento local de documentos privados. |
| Sin conexión | Fuera de SIGO 1.1 (requiere sincronización, conflictos, revalidación de permisos y protección de datos en el dispositivo). |

## 5. Brechas frente al código existente

| Aspecto | Estado actual | Cambio requerido |
|---|---|---|
| Auditor en órdenes | `OperacionPolicy::view` y `Operacion::scopeVisiblePara`: acceso global. | Procesos asignados; órdenes sin proceso excluidas. |
| Auditor en actividades | `ActividadPolicy::view`: acceso global. | Solo actividades de órdenes accesibles. |
| Auditor en proyectos | `ProyectoPolicy::view`: acceso global. | Procesos asignados. |
| Auditor en recursos | `RecursoPolicy::view` y `verHistorial`: acceso global. | Según `DECISIONES_D06_D12.md` §3.3. |
| Auditor en áreas | `AreaPolicy`: consulta de todas las áreas e integrantes (`verIntegrantes`). | Estructura mínima de las áreas de sus procesos. |
| Contadores, búsquedas e informes | Derivan de los mismos alcances globales. | Usar el criterio común de §2.1. |
| Órdenes sin proceso | `operaciones.proceso_id` admite nulos (órdenes anteriores a M5.1); también `recursos.proceso_id`. | Exclusión del Auditor y procedimiento de regularización (§3). |
| Designaciones excepcionales | No existen. | Acceso limitado al acto, sin filas en `proceso_usuario` (§2.3). |
| Inactivación de área | `CambiarEstadoArea` bloquea con integrantes activos u órdenes no terminales. | Conservar. |
| Inactivación de proceso y subárea | Se inactivan sin comprobar dependencias; los activos no se habilitan en un proceso inactivo; las ocurrencias M6 quedan bloqueadas si una referencia deja de estar vigente. | Comprobar en todas las altas que no se seleccionen estructuras inactivas, y que los actos de cierre de trabajo existente sigan permitidos (§1.2). |
| QR | No existe. | Identificador opaco, invalidable y regenerable; ruta autenticada que resuelve a la ficha autorizada; alternativa manual. |
| Consulta económica del Administrador (A-04) | `Rol.php` concede al Administrador `presupuestos.consultar` y `presupuestos.gestionar`; ve importes, comprobantes y la sección económica de `PanelOperativo` en todas las áreas. | Retirar el detalle económico en Policies, Actions, consultas, panel (solo recuentos), exportaciones, descargas y bitácora (campos económicos ocultos). |
| Administrador operativo (A-03) | Gestiona órdenes, clasifica y asigna tickets (M7), asocia tickets a proyectos (M8.5), gestiona planes, recursos, contratos y presupuestos. | Retirar las acciones operativas y conservar las administrativas (§2.4). |
| Textos de permisos provisionales (C-02) | `REQUERIMIENTOS_SIGO.md` (M8 proyectos, M9 recursos, M10 presupuestos) y `ARQUITECTURA_SIGO.md` (M5.2, matriz de proyectos) describen el alcance global del Auditor como permiso vigente. | Anotarlos como comportamiento provisional superado por §2.2, sin borrar la descripción histórica (pendiente de autorizar la edición de esos documentos). |

## 6. Requisitos de migración

- Migraciones nuevas y aditivas; las históricas ejecutadas en bases persistentes no se editan.
- **Auditor y áreas:** cambios de Policies, scopes y consultas, sin migración de datos.
- **Regularización:** tabla de propuestas con orden, proceso propuesto, evidencia, proponente, validador, fechas,
  estado y motivo; la vinculación se aplica solo tras la validación. Sin poblado masivo automático.
- **Designaciones excepcionales:** el modelo de designaciones de D-04/D-06/D-12 con ámbito, vigencia y revocación.
- **QR:** columna o tabla de identificadores opacos únicos por activo o recurso, con estado (vigente o invalidado),
  autor y fecha. Los identificadores se generan aleatoriamente, no a partir del ID o del código.
- Estrategia de `ARQUITECTURA_SIGO.md` (ampliar, poblar con correspondencias revisadas, validar, endurecer), con
  revisión y autorización separadas antes de ejecutar sobre datos existentes. Compatibilidad con SQLite y Percona
  8.4.

## 7. Pruebas de aceptación

Cubrir los cuatro roles, usuarios inactivos, asignaciones revocadas y manipulación de IDs.

**D-01**
1. Un área con integrantes activos u órdenes no terminales no puede inactivarse.
2. Con el proceso o la subárea inactivos, no se pueden crear órdenes, planes, reservas, activos ni reglas sobre
   ellos (pantalla, ruta directa e IDs manipulados).
3. Una orden abierta de un proceso inactivo puede recibir recepción, conformidad y finalización por las personas
   autorizadas.
4. Una reserva existente sobre un proceso inactivo puede entregarse y devolverse; no se crean reservas nuevas.
5. Un plan con referencias inactivas no genera ocurrencias; al reactivar no se generan ocurrencias de fechas
   pasadas.

**D-02**
6. El Auditor ve solo órdenes, actividades, proyectos y recursos de sus procesos asignados, en listados, fichas, URL
   directa, búsquedas, contadores, descargas y exportaciones PDF/XLSX.
7. El Auditor no ve órdenes sin proceso, ni por listado ni por URL; el Administrador sí las conserva visibles.
8. En recursos sin proceso, el Auditor solo ve las reservas y movimientos vinculados a órdenes accesibles.
9. El Auditor ve solo la estructura mínima de las áreas vinculadas a sus procesos y no sus integrantes de otras
   áreas; ver un área no da acceso a sus órdenes.
10. Al revocar la asignación de proceso de un Auditor, pierde el acceso inmediatamente.
11. Una designación excepcional permite solo el acto autorizado; no muestra listados del proceso ajeno ni crea filas
    en `proceso_usuario`; vencida o revocada, impide nuevas decisiones y conserva las anteriores.
12. Regularización: una propuesta sin evidencia o validada por su proponente se rechaza; una validada vincula la
    orden sin cambiar autores ni fechas y queda auditada; no existe asignación automática.

**D-09**
13. Escanear un QR sin sesión exige iniciar sesión; con sesión y permiso abre la ficha.
14. Un usuario sin permiso, un identificador inexistente y uno invalidado reciben la misma respuesta, sin revelar
    datos.
15. Regenerar un QR invalida el anterior y queda auditado.
16. El QR no contiene ID secuencial, código de negocio, datos personales ni credenciales.
17. Las fichas abiertas desde el celular no almacenan documentos privados en el dispositivo.

## 8. Pendiente de ratificar

- Evidencias admisibles y responsable de validar la regularización de órdenes sin proceso.
- Información estructural mínima de áreas visible para el Auditor.
- Política de invalidación y regeneración de identificadores QR.
- Alcance del Operador en áreas y órdenes sin proceso (se conserva la regla actual).
- Nueva ratificación de la modificación de D-01 sobre planes (§1.3).
