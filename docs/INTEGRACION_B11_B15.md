# SIGO 1.1 — Integración de B-11, B-12, B-13 y B-15 (parcial)

- **Destino:** `feature/sigo-11-fase6-integracion` (`C:\Docker_php8\SIGO-fase6`), sobre `f9dd3e9`. Consolidado localmente: código y pruebas en `09c5b80`, documentación en el commit siguiente. Sin push ni merge.
- **Validación:** regresión conjunta de 1.789 pruebas y 28.482 aserciones, sin fallos, en SQLite en memoria.
- **Orígenes:** `feature/sigo-11-b11-b13` (34 cambios) y `feature/sigo-11-b12-b15` (27 cambios), ambos sobre `f9dd3e9`; se conservan intactos.
- **Respaldo:** `C:\Docker_php8\SIGO-respaldos\integracion-b11-b15-fase6-20261201-0727`. Contiene un `MANIFIESTO.sha256`, el estado y el parche por origen.
- **Detalle de cada entrega:** `AVANCE_B11_B13.md` y `AVANCE_B12_B15.md`.

## 1. Coincidencias y resoluciones

- **Archivo modificado por ambas entregas:** solo `tests/Feature/Recursos/HistorialMovimientosReservaE22Test.php`, el inventario de migraciones.
  - Se conservan ambas migraciones en su orden real de ejecución.
  - Ninguno de los dos archivos se sustituyó entero.
- **Archivos compartidos por tema, sin solapamiento de líneas:**
  - **B-12/B-15 modificó:**
    - `RegistrarAuditoria`: campo `motivo` en proceso, subárea y área;
    - `bootstrap/app.php`: middleware de descargas;
    - `Proceso`;
    - controladores de áreas, procesos y actividades.
  - **B-11/B-13 modificó:**
    - `routes/web.php`;
    - `TicketPolicy`;
    - los controladores de operaciones y tickets;
    - las vistas de operaciones y tickets.
  - Los dos conjuntos son disjuntos.
- **Migraciones:**
  - `2028_05_01_000001_independencia_revisor_incidencias_ordenes_b11_b13.php` se ejecuta antes que `2028_05_01_000001_versionar_evidencias_actividad_b15.php` (mismo prefijo; orden alfabético).
  - No dependen entre sí: tablas `recepciones_orden` y `vinculos_ticket_orden` frente a `evidencias`.
  - No se renombró ninguna.

## 2. Corrección de integración

`VincularTicketOrden` rechaza ahora asociaciones nuevas cuando la subárea de la orden, el área de la orden o el área del proceso están inactivas.

- **Por qué:** el criterio de B-12 es que una estructura inactiva no admite asignaciones nuevas.
- **Qué se conserva:** las asociaciones existentes.
- **Qué no cambia:** ni la consulta ni la evaluación de incidencias.

## 3. Revisiones cruzadas

**B-11 con B-15**
- Una versión nueva de evidencia es una fila nueva de `evidencias` con su autor. `IndependenciaRevisor` ya cuenta a ese autor como ejecutor, así que quien sube una versión no puede revisar la recepción.
- Tras la solicitud o la decisión de la recepción no se admiten versiones nuevas: se mantiene el control de `agregarEvidencia`.
- El registro de independencia y la recepción decidida son inmutables.
- La **evidencia documental propia del revisor no existe**. La evidencia de la revisión sigue siendo el registro de independencia, la huella revisada y las observaciones.

**B-12 con B-13**
- Inactivar una subárea o un proceso conserva el vínculo, el ticket y el requisito pendiente de la orden.
- La consulta autorizada sigue disponible para el Supervisor de la orden y el Auditor asignado.
- No se crean vínculos nuevos.
- Con el proceso inactivo, M7 no permite gestionar el ticket: ni asociar, ni retirar, ni verificar su resolución. El expediente previo queda conservado y su atención depende de **B-18**, como ya documenta B-12.
- Un área con una orden abierta no se inactiva (regla existente). Esto evita dejar incidencias sin estructura.

**Permisos documentales**
- La clasificación (`operativa` u `operativa_sensible`) **no modifica el acceso**: decide `ActividadPolicy::view`.
- Las evidencias históricas sin clasificar no obtienen permisos adicionales y se registran como `sin_clasificacion_historica`.
- Otra área: 403, sin evento.
- Las descargas autorizadas, incluidas las de versiones anteriores, generan `documento.descarga` con actor, fuente, identificador, versión y clase. El evento no incluye la ruta ni el nombre del archivo.
- El Administrador conserva la **consulta global previa** de actividades (`ActividadPolicy::view`, anterior a esta entrega) y sus descargas quedan auditadas. No adquiere facultades operativas: no decide recepciones ni gestiona tickets por su rol.

## 4. Estado real de cada brecha

| Brecha | Estado |
|---|---|
| B-11 | Implementada e integrada sin confirmar. Regla D-07 provisional. Excepción técnica entre áreas bloqueada. Evidencia documental del revisor pendiente. |
| B-12 | Implementada e integrada sin confirmar. La pausa de planes por D-01 sigue pendiente de ratificar (bloqueo seguro activo). Los tickets previos a la inactivación quedan para B-18. |
| B-13 | Implementada e integrada sin confirmar. El criterio «consulta completa sin asociaciones = cumplido» está pendiente de ratificar. |
| B-15 | **PARCIAL.** Implementado: clasificación y versiones inmutables de evidencias de actividad, SHA-256 y auditoría mínima de descargas privadas. Sin clasificación de otras familias documentales y sin avisos por versión, porque D-10 no define la sensibilidad ni los destinatarios. |

## 5. Incidencias conocidas

1. **D-07 sin ratificar.** Se mantiene como provisional en cada decisión.
2. **Designación técnica excepcional entre áreas.** No implementada; esa vía queda bloqueada.
3. **Evidencia documental específica del revisor.** Pendiente; depende de B-15 y D-10.
4. **Órdenes sin incidencias asociadas = cumplido.** Pendiente de ratificación.
5. **Clasificación general y avisos D-10.** Pendientes.
6. **`RegistrarTicket` falla con error 500 si la solicitud omite `subarea_id`.**
   - Es un defecto anterior a esta integración.
   - No afecta al formulario, que siempre envía el campo.
   - No se corrigió por no ser necesario para integrar.
7. **Texto desactualizado de la matriz sobre órdenes generales y preventivas.** Corregido en `CIERRE_FUNCIONAL_SIGO_1_1.md`.
8. **Motivos de estado guardados como valores de auditoría.** B-12 los guarda en `valores` de proceso, subárea y área. El comentario de `RegistrarAuditoria` dice que los motivos no se copian.
   - Es una decisión de la entrega B-12 para auditar los motivos exigidos.
   - Se deja registrada para revisar con la política de bitácora; no se modificó.

## 6. Certificación pendiente

Faltan por validar en Percona/MySQL 8.4 aislado:

- triggers y restricciones de ambas migraciones;
- concurrencia de vínculos, recepciones y versiones.

SQLite no sustituye esa validación.
