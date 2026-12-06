# Plan de cierre de la versión reducida

Rama `feature/sigo-reducido`. Punto de partida: commit `6e1fad0` más la parte 1 de la migración destructiva sin
confirmar (unos 290 archivos en el árbol de trabajo; `2029_01_13_000001_retirar_modulos_anteriores.php`,
`app/Support/Zona.php` y `tests/Feature/Migraciones/RetiroModulosAnterioresTest.php`).

Reglas que se mantienen en todas las fases: trabajo local; sin Oracle Cloud, sin `.env`, sin bases externas; PHP en
`C:\php84\php.exe`; PHPUnit por archivo; Vite solo en una copia `git archive` en TEMP; commits locales con archivos
concretos; push, despliegue y cualquier migración sobre datos reales solo con autorización expresa.

Las fases siguen el orden acordado. Cada una termina con la regresión afectada en verde, Pint (`app routes
database/seeders tests`, nunca `database/migrations`), `git diff --check` y un commit local.

---

## Fase 1 — Cerrar la parte 1 de la migración destructiva

**Hecha (2026-12-06):** commit `8509e0e`, regresión 75/75. La regresión destapó y se corrigieron la cobertura preventiva
(consultaba `planes_mantenimiento`), la ficha del tipo de activo, el reporte de inventario y el middleware de descargas.

1. Regenerar el autoload: `C:\php84\php.exe C:\composer\composer.phar dump-autoload --no-scripts`.
2. Regresión completa por tramos (`scratchpad/regresion/tramo.sh`).
3. Corregir las pruebas que fallen. Criterio: borrar las que solo verifican módulos retirados y adaptar las que cubren
   funciones vigentes. Casos ya conocidos:
   - Usan clases borradas: `Activos/MigracionActivosTest`, `Procesos/MigracionProcesosTest`, `Activos/ActivosTest`,
     `Activos/PeriodosIndisponibilidadB25Test`, `Infraestructura/CrudMantenimientosFase2Test`, `Qr/CodigosQrTest`.
   - Listas de migraciones o tablas borradas: `MigracionesM3Test`, `MigracionesM4Test`, `MigracionesM5Test`,
     `Migraciones/IdentificadoresMysqlTest`, `Integracion/InteraccionesB26B31Test` (añadir la migración nueva al final),
     `Tickets/MigracionTicketsM71Test`, `Concurrencia/RollbackMulticonexionE23BTest`.
4. Pint y `git diff --check` (dejar `SolicitudCompraController.php` como viene de HEAD).
5. Commit «parte 1 de la migración destructiva» con `git add -u` más los archivos nuevos.
6. Actualizar `docs/AVANCE_VERSION_REDUCIDA.md` y commit de documentación.

**Terminado cuando:** regresión 100 % en verde y los dos commits hechos.

## Fase 2 — Parte 2: retirar áreas, subáreas y procesos

Primero se pasan a la infraestructura los módulos que aún usan área o proceso; la migración va al final.

1. **Diseño breve** (decisiones que necesitan visto bueno antes de programar, ver «Decisiones pendientes»).
2. **Migrar módulo por módulo**, cada uno con su commit y sus pruebas:
   1. Acceso: retirar el respaldo transitorio de `AlcanceInfraestructura` y las reglas por área/proceso de las
      políticas (activos, mantenimientos, tickets, materiales, compras, proveedores, medición, reportes).
   2. Usuarios: `area_id` y asignaciones a procesos → infraestructura base y titularidad; pantallas de usuarios.
   3. Activos y tipos de activo: proceso obligatorio → infraestructura; tipos de activo como catálogo global (se retira
      `proceso_tipo_activo`).
   4. Proveedores: registro global sin homologación ni alcance (se retiran homologación, regularización B-31 y
      `FacultadesContractuales`).
   5. Compras: solicitudes y órdenes por infraestructura; solicitud solo de operadores desde su tarea; aprobación del
      Supervisor de su infraestructura.
   6. Materiales y almacenes: retirar `area_id`/`proceso_id` (ya tienen infraestructura); permisos `recursos.*`.
   7. Presupuesto: retirar la distribución por área y dejar el estado de cuenta por infraestructura (etapa 6).
   8. Medición y tickets: facultades y avisos por infraestructura.
   9. Reportes: filtros área/proceso → infraestructura.
   10. Seeders de demostración y pantallas/rutas de áreas, subáreas y procesos.
3. **Migración destructiva parte 2:** poblar las columnas de infraestructura con correspondencias revisadas, comprobar
   que no quedan filas sin correspondencia (si quedan, detenerse sin cambios) y borrar `areas`, `subareas`, `procesos`,
   `proceso_usuario`, `area_supervisor`, `aprobadores_area`, `proceso_tipo_activo`, `asignaciones_presupuesto_area`,
   `historial_asignaciones_presupuesto`, `reasignaciones_presupuesto` y las columnas `area_id`/`proceso_id`/`subarea_id`.
   Sin `down()`; prueba de datos como `RetiroModulosAnterioresTest`.

**Terminado cuando:** ningún archivo de `app`, `resources` o `routes` usa área, subárea ni proceso, y la regresión
está en verde.

## Fase 3 — Pendientes funcionales menores

1. Compras por infraestructura (si no quedó cerrado en la fase 2.5).
2. Reporte anónimo por QR unido a tickets: el reporte crea o alimenta un ticket del activo.
3. Presupuesto solo por infraestructura (si no quedó cerrado en la fase 2.7).
4. Permisos `recursos.*` renombrados a permisos de materiales.
5. Restos: etiquetas históricas de `AvisoInterno` (conservar las necesarias para mostrar avisos guardados) y permisos
   de módulos retirados en `Rol` (`operaciones.*`, `actividades.*`, `contratos.*`, `catalogo.*`, etc.).

## Fase 4 — Verificación

1. Regresión completa en verde.
2. `npm run build` en una copia `git archive` en TEMP (nunca en el repositorio).
3. Recorrido de pantallas por rol (Administrador, Supervisor, Supervisor financiero, Operador, Auditor): enlaces rotos,
   403 y 404; ampliar `EnlacesSegunPermisoTest` si aparece algo.
4. Escenario de aceptación `Aceptacion/FallaUpsTest`.

## Fase 5 — Documentación

1. `docs/AVANCE_VERSION_REDUCIDA.md`, `docs/SIGO_VERSION_REDUCIDA.md` y la guía `/guia`.
2. `README.md` y `AGENTS.md` (siguen describiendo los once módulos y las fases anteriores).
3. Esquema final y requisitos del servidor: Python 3 (riesgo predictivo), `php artisan schedule:run` para
   `prediccion:avisos`.

## Fase 6 — Publicación (requiere autorización)

1. Decidir el destino: sitio nuevo o sigo-pruebas (hoy en `ffce7be`).
2. Push de `feature/sigo-reducido`.
3. Respaldo verificado de la base de destino antes de migrar (las migraciones destructivas no se revierten).
4. Despliegue: `composer install`, migraciones, assets compilados, cron.
5. Carga de datos: demostración (`DemoInfraestructuraSeeder` con `demo.seed_autorizado`) o carga manual.

## Fase 7 — Opcional, después

1. Revisión del asesor de la matriz de permisos y los estados del documento de diseño.
2. Pruebas de concurrencia contra MySQL/Percona real (préstamos, inventario, compras).

## Fase 8 — Seguridad y datos

1. Archivos privados huérfanos de los módulos borrados: comando auditado de limpieza, solo después del respaldo y con
   autorización (irreversible).
2. Notificaciones antiguas que ya no abren nada: marcarlas como leídas o archivarlas.
3. Bitácora: el historial de auditoría muestra «registro retirado» para entidades que ya no existen.
4. Configuración: revisar `config/recursos.php`, `config/revision.php` (`administrador_gestiona_tareas`) y variables
   que ya no se usen, sin tocar el `.env` real.

> Recomendación: los puntos 2–4 son baratos y conviene hacerlos antes de la fase 6; el punto 1 necesita el respaldo.

## Fase 9 — Calidad

1. Rendimiento: N+1 en el panel por infraestructura, el plan de ejecución y los reportes con datos realistas.
2. Accesibilidad y móvil de las pantallas nuevas (organización, préstamos, finanzas, proyectos, avisos de riesgo).
3. Recorridos de punta a punta del Supervisor financiero y de la sustitución de supervisor.

## Fase 10 — Operación

1. Respaldos automáticos y monitoreo del sitio nuevo.
2. Manual breve por rol para quienes cargan los datos.

---

## Decisiones para la fase 2

Resueltas con el documento de diseño «SIGO versión reducida: infraestructura crítica» (referencia del sistema final):

1. **Tipos de activo:** catálogo global. Desaparece la aplicabilidad tipo–proceso (`proceso_tipo_activo`) y no se
   sustituye por una aplicabilidad por infraestructura; el activo pertenece a una infraestructura.
2. **Proveedores y contratistas:** registro simple y global, asignable a tareas, sin cuenta de usuario y **sin
   homologación**. Se retiran el alcance por área/proceso, la homologación (`solicitudes_homologacion`,
   `alcances_homologacion`), la regularización de alcance B-31 y `FacultadesContractuales`. En proyectos externos e
   híbridos se registra el contrato (texto) del contratista, como ya hace la etapa 7.
3. **Administrador y Auditor:** el Administrador administra todo el sistema sin importes; el Auditor consulta todas las
   infraestructuras, también las finanzas, en solo lectura. Ninguno necesita asignaciones.
4. **Presupuesto:** institucional, distribuido por infraestructura. La distribución por área desaparece.
5. **Compras y materiales:** los solicita solo el operador desde su tarea; los aprueba el Supervisor de su
   infraestructura.

Siguen pendientes:

- **Correspondencia de datos existentes:** si hay datos reales que conservar, hace falta asignar cada área y proceso a
  una infraestructura. Si la nueva versión arranca con base vacía o con la demostración, no hace falta.
- **Presupuesto histórico por área:** conservarlo exportado o descartarlo (solo importa si hay datos reales).
- **Matriz de permisos y estados:** el documento la marca «Para aprobar» por el asesor (fase 7).

## Brechas frente al plan de etapas 0–9 (revisión del código local, 2026-12-06)

| Etapa | Estado | Qué falta | Fase del cierre |
|---|---|---|---|
| 0 | Hecha en lo técnico | Visto bueno del asesor a la matriz de permisos y estados («Para aprobar»). | 7 |
| 1 | Parcial | `AlcanceInfraestructura` conserva el respaldo transitorio por área y proceso. | 2 |
| 2 | Parcial | Áreas, subáreas y procesos siguen en código, modelos y tablas; la migración de los demás módulos (parte 1) está escrita y sin confirmar. | 1 y 2 |
| 3 | Hecha | El estado «finalizado» se muestra como «Cerrado»; el predictivo ya existe. | — |
| 4 | Hecha con matiz | El lote solo tiene «disponible / bloqueado / defectuoso»; «reservado, entregado, consumido, pendiente de devolución» se deducen de solicitudes y movimientos, sin estado propio. Transferencias parciales por cantidad, sin estado «autorizada parcial». | 4 (decidir) |
| 5 | Parcial | La solicitud de compra la pueden crear Operador y Supervisor (el plan dice solo el operador desde su tarea). Los proveedores conservan homologación (el plan dice sin homologación). Estados de compra repartidos entre solicitud y orden. | 2 y 3 |
| 6 | Parcial | Convive con el presupuesto por área (asignaciones, historial y reasignaciones por área). | 2 |
| 7 | Hecha | — | — |
| 8 | Hecha con diferencia | El análisis usa solo la biblioteca estándar de Python (regresión lineal propia), no pandas ni scikit-learn como dice el plan. | 5 (documentar) |
| 9 | Parcial | El catálogo de reportes no incluye un reporte de presupuesto (el económico anterior se retiró). El escenario UPS está probado en local (`FallaUpsTest`), no en sigo-pruebas. | 3 y 6 |

## Contraste con el documento de diseño (revisar en la fase 4)

Comprobar en el recorrido por rol que estén completos, además de lo ya hecho en las etapas 0–9:

- Estados de compra «Devuelta», «En trámite», «Pagada» y «Cerrada», y el cierre de una compra incompleta con
  autorización del Supervisor.
- Solicitud de materiales y transferencias con «Autorizada parcial»; material por lote con «Reservado» y «Pendiente de
  devolución».
- Reclamo con «Sustitución recibida», «Reembolso confirmado» (lo confirma el Supervisor financiero) y «Rechazado».
- Ejercicio presupuestario «Abierto / En cierre / Cerrado» y saldos que vuelven al institucional.
- Menú de nueve secciones con la visibilidad por rol de la tabla del documento.
- Matriz de permisos fila por fila (prueba de acceso por acción y rol).
- Escenario UPS de los 20 pasos del documento (hoy cubierto por `FallaUpsTest`).
