# Integración B-22, B-23, B-24 y B-30 en `feature/sigo-11-fase6-integracion`

Integración local consolidada, con autorización, en dos commits locales: código y pruebas en `6eb0e938bc5b01fa1d7b532edb8db9995a175048` y esta documentación en el commit siguiente. Sin merge, push, despliegue ni migraciones persistentes.

| Worktree | Rama | HEAD |
|---|---|---|
| `SIGO-fase6` (destino) | `feature/sigo-11-fase6-integracion` | `903cf077ee24c7f9de81573d880aaea3561c4bc8` (inicial) |
| `SIGO-b22-b30` (origen 1) | `feature/sigo-11-b22-b30` | `903cf07` |
| `SIGO-b23-b24` (origen 2) | `feature/sigo-11-b23-b24` | `903cf07` |

Antes de integrar, el destino estaba limpio y los tres worktrees partían del mismo commit.

## 1. Orígenes y respaldo

- **Origen 1 (B-22/B-30):** 41 archivos, 37 modificados y 4 nuevos. Su estado Git mostraba 39 entradas porque agrupaba `tests/Feature/Seguridad/` en una sola. Detalle en `AVANCE_B22_B30.md`.
- **Origen 2 (B-23/B-24):** 24 archivos, 21 modificados y 3 nuevos. Detalle en `AVANCE_B23_B24.md`.
- **Respaldo:** `C:\Docker_php8\SIGO-respaldos\integracion-b22-b23-b24-b30-20261201-111730`.
  - **Contenido:**
    - `HEADS.tsv` y el estado Git de cada origen;
    - copias de los archivos modificados y nuevos;
    - `cambios-rastreados.patch` y `archivos-nuevos.patch` por origen;
    - `SHA256SUMS.tsv` por origen;
    - `COINCIDENTES.txt`;
    - `RESPALDO.SHA256` (75 entradas);
    - `TRANSFERIDOS.txt` e `INTEGRADO-SHA256.tsv`.
  - **Integridad verificada:**
    - el manifiesto global tiene 0 discrepancias;
    - las copias coinciden con su origen;
    - aplicados sobre `903cf07` limpio (extraído con `git archive`), los parches reproducen byte a byte los 41 + 24 archivos.
  - **Exclusiones:** no se respaldaron `vendor`, `node_modules`, archivos privados ni de entorno.
- **Orígenes sin cambios:** se comprobaron sus hashes antes de la transferencia y otra vez al final.

## 2. Método

1. **Ensayo aislado** sobre `903cf07`, extraído con `git archive` a un directorio temporal, sin crear worktrees ni tocar el repositorio principal:
   - se aplicó primero B-22/B-30 completo;
   - se copiaron los 20 archivos de B-23/B-24 que no coinciden con los de B-22/B-30, con hash idéntico al origen;
   - los 4 archivos coincidentes se combinaron a tres vías (`git merge-file --diff3`) contra la base común y los conflictos se resolvieron por contenido.
2. **Validación del ensayo:** suite completa por bloques (181 archivos, 1833 pruebas, 0 fallos). Después se añadieron las pruebas cruzadas (6 pruebas, 113 aserciones, OK).
3. **Transferencia al destino** de 62 archivos (41 + 24 − 4 coincidentes + 1 prueba cruzada):
   - todos con hash idéntico al ensayo;
   - los 57 no combinados, idénticos a su origen;
   - ningún cambio fuera del conjunto.

## 3. Conflictos y resolución

| Archivo | Tipo | Resolución |
|---|---|---|
| `app/Enums/Rol.php` | Textual | B-30: `operaciones.gestionar` y `actividades.gestionar` solo para el Supervisor; `recursos.gestionar`, `mantenimiento.gestionar`, `proyectos.gestionar` y `contratos.gestionar` para Administrador y Supervisor (administración, sin actos operativos, que limitan las Policies). B-23: `presupuestos.consultar` solo para Supervisor y Auditor. B-22 ya se había combinado sin conflicto (`tickets.gestionar` y `tickets.supervisar` solo del Supervisor). El resultado es exactamente B-23 más los cambios de B-22/B-30. |
| `app/Policies/OperacionPolicy.php` | Sin conflicto textual; revisada por significado | Métodos disjuntos. B-30 cambia `create`, `gestiona` (sin la rama del Administrador) y `verHistorial` (Administrador y Auditor vía `view`). B-23 cambia `verDetalleEconomico` (`false` para el Administrador). `verPresupuesto` exige `presupuestos.consultar`. La lectura operativa (`view`) nunca concede detalle económico. |
| `tests/Unit/RolTest.php` | Textual | Una sola aserción que excluye para el Administrador la unión de ambas retiradas: `operaciones.gestionar`, `actividades.gestionar`, `tickets.gestionar`, `tickets.supervisar` y `presupuestos.consultar`, además de las exclusiones previas. Se conserva el bucle B-22/B-30 que exige que los permisos operativos sean exclusivos del Supervisor. No se eliminaron aserciones. |
| `docs/CIERRE_FUNCIONAL_SIGO_1_1.md` | Textual | Fila B-22 de origen 1 y filas B-23/B-24 de origen 2, sin alterar su contenido. Después se actualizó el estado de integración de las filas B-22, B-23, B-24 y B-30. |

Ninguna otra prueba cambió en ambos orígenes, y la suite completa del ensayo no exigió ajustes adicionales. Las pruebas de B-23 ya usaban un Supervisor designado o un Auditor asignado como actor económico, y las de B-30 no dependían de que el Administrador viera importes.

## 4. Matriz de roles final

| Facultad | Administrador | Supervisor | Operador | Auditor |
|---|---|---|---|---|
| Consultar órdenes, actividades, tickets y recursos | Todas (`view`) | Su área y procesos asignados | Lo vinculado a su trabajo | Procesos asignados |
| Historial operativo | Sí, con eventos económicos proyectados (B-24) | Si gestiona | No | Procesos asignados, íntegro |
| Triage M7: clasificar, asignar, derivar, vincular, observar | No (B-22) | Proceso activo asignado y área supervisada | No | No |
| M5: crear, editar y cambiar estado de órdenes; actividades | No (B-30) | Su área y proceso | Ejecuta sus actividades | No |
| M6: omitir ocurrencias | No (B-30) | Supervisor del proceso y área | No | No |
| M6: definir, editar, activar y suspender planes | Sí (**pendiente de decisión**) | Supervisor del proceso y área | No | No |
| M9: reservar, entregar, devolver, cancelar, liberar, inactivar, cambiar disponibilidad | No (B-30) | Área custodia con el proceso al alcance | No | No |
| M9: alta, datos descriptivos, área custodia e historial del recurso | Sí | Su área | No | No |
| Préstamos B-17: aprobar, entregar, devolver | Bloqueado para todos (D-12 §8) | Bloqueado | Bloqueado | Bloqueado |
| Catálogos presupuestarios y designaciones económicas | Administra (D-04) | No | No | No |
| Presupuesto de la orden | No (B-23) | Responsable (D9) o designado vigente | No | Procesos asignados |
| Gastos, pagos, conciliación, comprobantes | No (B-23) | Designación vigente en su ámbito | No | Procesos asignados |
| Panel financiero, R6, tendencias económicas | No (B-23) | Solo órdenes de su ámbito económico | No | Procesos asignados |

## 5. Pruebas cruzadas (`tests/Feature/Seguridad/IntegracionB22B23B24B30Test.php`)

| Prueba | Puntos del encargo |
|---|---|
| `test_administrador_lee_la_orden_y_su_historial_sin_gestionarla_ni_ver_importes` | 1, 2, 3, 10, 11, 14 |
| `test_administrador_conserva_la_administracion_legitima` | 4 |
| `test_supervisor_responsable_consulta_el_presupuesto_sin_gastos_ni_pagos_y_gestiona_la_orden` | 5, y que la privacidad no bloquea operaciones legítimas |
| `test_designacion_economica_vigente_en_su_ambito_y_sin_efecto_vencida_revocada_o_fuera_de_ambito` | 6, 7, 11 |
| `test_auditor_limitado_a_procesos_asignados_y_operador_sin_economia` | 8, 9 |
| `test_separacion_m5_m6_m9_y_compatibilidad_b17_b18` | 12, 13 |

Resultado: 6 pruebas y 113 aserciones, todas OK.

Siguen vigentes las pruebas propias de cada entrega:

- de B-22/B-30: `TriageSinAdministradorB22Test`, `FacultadesOperativasAdministradorB30Test`, `OmitirOcurrenciaSinAdministradorB30Test` y `ProyectosM81Test::test_b30_…`;
- de B-23/B-24: `PrivacidadEconomicaB23B24Test`.

## 6. Validación

- **Dirigidas en el destino:**

  | Suite | Pruebas | Aserciones | Resultado |
  |---|---|---|---|
  | `tests/Feature/Seguridad` | 20 | 267 | OK |
  | `RolTest` | 9 | 79 | OK |
  | `PrivacidadEconomicaB23B24Test` | 4 | 59 | OK |

- **Validación general por bloques, no monolítica.** Con unos 1,3–1,5 GB de RAM libre, una regresión monolítica no era razonable: la anterior se interrumpió por falta de memoria. Condiciones:
  - 16 bloques secuenciales, con un único PHPUnit a la vez;
  - PHP 8.4.28 y SQLite `:memory:`;
  - `memory_limit` de `phpunit.xml` sin cambios (256 MB);
  - RAM libre mínima de 700 MB comprobada antes de cada bloque;
  - configuración por bloque derivada de `phpunit.xml` con la lista explícita de archivos;
  - informes JUnit por bloque.

  | Bloque | Archivos | Pruebas | Aserciones |
  |---|---|---|---|
  | B01 Unit | 9 | 68 | 362 |
  | B02 Feature (raíz) | 12 | 44 | 525 |
  | B03 Actividades, Activos, Areas | 17 | 147 | 1433 |
  | B04 Calendario a Despacho | 18 | 171 | 2401 |
  | B05 Módulos menores | 11 | 90 | 1117 |
  | B06 Mantenimiento, Notificaciones | 7 | 95 | 1417 |
  | B07 Operaciones | 7 | 59 | 492 |
  | B08 Ordenes | 11 | 77 | 1459 |
  | B09 Presupuestos 1 | 12 | 255 | 5264 |
  | B10 Presupuestos 2 | 13 | 130 | 2770 |
  | B11 Presupuestos 3 | 13 | 140 | 3348 |
  | B12 Proyectos | 11 | 160 | 2215 |
  | B13 Recursos 1 | 9 | 179 | 1291 |
  | B14 Recursos 2 | 8 | 57 | 500 |
  | B15 Reportes, Seguridad, Tickets | 20 | 125 | 4175 |
  | B16 Usuarios | 4 | 44 | 337 |
  | **Total** | **182** | **1841** | **29 106** |

  La tabla corresponde a la validación final de la consolidación (§6 bis), ejecutada sobre el código del commit `6eb0e93`. La validación de la integración, antes de los ajustes de interfaz, dio 1839 pruebas y 29 076 aserciones; ya no sirve como validación del código final.

  - **Resultado:** 0 fallos, 0 errores, 0 omisiones y 0 advertencias, ejecutado con `--display-warnings`, `--display-skipped`, `--display-deprecations` y `--display-notices`.
  - **Cobertura:** el inventario tiene 182 archivos `*Test.php`. Los JUnit acreditan que se ejecutaron los 182, ninguno ausente y ninguno repetido.
  - **Correspondencia con el destino:** la copia de pruebas coincidía archivo por archivo con el destino (`app`, `tests`, `routes`, `database`, `config` y `resources/views`).
  - **Límite del método:** no detecta interferencias entre pruebas de bloques distintos dentro de un mismo proceso. Cada prueba usa `RefreshDatabase` sobre SQLite en memoria.
- **Comprobaciones complementarias (código final):**
  - `php -l`: 59 archivos PHP sin errores.
  - Pint `--test` sobre esos archivos: pasa.
  - `git diff --check` y `git diff --cached --check`: limpios.
  - Blade de `mantenimiento/planes/show.blade.php`, `proyectos/editar.blade.php` y `recursos/partials/formulario.blade.php` compiladas y verificadas con `php -l`.
  - Sin cambios de CSS ni JS: Vite no aplica.
  - Los 62 archivos del commit de código coinciden byte a byte con la copia validada.
- **Controles del servidor:**
  - las consultas económicas agregadas (panel, R6, tendencias) usan `Operacion::finanzasVisiblesPara`;
  - gastos, pagos, conciliación, comprobantes, presupuesto, contratos y proyectos verifican `verDetalleEconomico` o `verPresupuesto` en el servidor;
  - las acciones operativas reautorizan dentro de la transacción.

## 6 bis. Ajustes de la consolidación

Correcciones mínimas de interfaz y comentarios, sin cambios en Policies, Actions, rutas, middleware ni autorizaciones:

| Archivo | Ajuste |
|---|---|
| `resources/views/proyectos/editar.blade.php` | Sin facultad `update` sobre la orden central, nombre, objetivo y fechas previstas se muestran como solo lectura (`readonly`, `aria-readonly`) con su valor vigente y un aviso. Alcance, modalidad y coordinador siguen editables. La supervisora no ve cambios. |
| `resources/views/recursos/partials/formulario.blade.php` | Al editar un recurso sin `RecursoPolicy::gestiona`, el estado administrativo se muestra como texto y se envía sin cambios en un campo oculto. El alta conserva el selector del estado inicial (D-12 §3.4 pendiente) y el Supervisor del área custodia también lo conserva. |
| `routes/web.php` | Comentarios de M6.1, operaciones, actividades y recursos alineados con B-30. El diff solo afecta a comentarios. |
| `tests/Feature/Proyectos/ProyectosM81Test.php` | `test_b30_el_formulario_muestra_al_administrador_los_datos_de_la_orden_como_solo_lectura`: comprueba los campos de solo lectura y los editables, la supervisora sin `readonly` y el 403 ante un envío manipulado. |
| `tests/Feature/Seguridad/FacultadesOperativasAdministradorB30Test.php` | `test_m9_formulario_muestra_al_administrador_la_disponibilidad_sin_ofrecerla_como_editable`: comprueba la consulta del estado sin selector, el selector en el alta y para el Supervisor, que el envío sin cambios se acepta y que el envío manipulado se rechaza. |

Resultados:

- **Dirigidas:** `FacultadesOperativasAdministradorB30Test`, 9 pruebas y 101 aserciones, OK; `ProyectosM81Test`, 51 pruebas y 492 aserciones, OK.
- **General:** se repitió por bloques sobre el código final, con los 182 archivos acreditados por JUnit y 1841 pruebas y 29 106 aserciones (tabla de §6). Antes de B10 el ejecutor se detuvo porque la RAM libre había bajado a 617 MB. Se reanudó desde B10 cuando la memoria se recuperó, sin repetir ni omitir bloques.

## 7. Estado por brecha

- **B-22: completa.** El Administrador es rechazado en el triage y el Supervisor del proceso es aceptado, por ruta y por acción. Con B-18, el triage sigue bloqueado en procesos inactivos.
- **B-23: completa en su alcance definido (M10/M11).** Límite contractual: el valor nominal de los contratos y sus documentos firmados pertenecen al expediente M8/B-09. `ContratoPolicy` sigue permitiendo su consulta contractual y la facultad contractual se rige por B-09 (`FacultadesContractuales`). Extender B-23 a ese expediente requiere una regla explícita.
- **B-24: completa en su alcance.** La proyección se aplica a los historiales de operación y usuario, que son los que reciben eventos económicos; el registro original queda intacto. Los historiales de actividad, área, plan y recurso no reciben eventos económicos de ninguna acción M10 ni contractual. Cualquier superficie nueva de auditoría deberá aplicar la proyección.
- **B-30: parcial.** M5, la omisión de ocurrencias M6 y los movimientos M9 están retirados. Quedan pendientes de decisión institucional los puntos de §8.

## 8. Decisiones pendientes (no se inventaron)

- **M8, Proyectos.** Efecto colateral de B-30, sin cambios en `ProyectoPolicy`.
  - El Administrador no registra proyectos, porque crearían su orden central M5.
  - Tampoco edita nombre, objetivo ni período, que viven en la orden.
  - Conserva la edición de alcance, modalidad y coordinador, la planificación de hitos, entregables y asignaciones, la consulta y el historial.
  - **Interfaz:**
    - el listado no le muestra «Registrar proyecto», coherente con el servidor;
    - la ficha le muestra «Editar proyecto» (`ProyectoPolicy::update` sigue permitido);
    - desde la consolidación, el formulario le presenta nombre, objetivo y fechas como solo lectura y deja editables alcance, modalidad y coordinador;
    - el servidor sigue respondiendo 403 si se envían cambios de nombre, objetivo o fechas.
  - Queda pendiente de ratificación decidir si es una función administrativa (con una facultad expresa distinta de `operaciones.gestionar`) o si hay que alinear `update` y `planificar`.
- **M6.** Definir, editar, activar y suspender planes, sin modificación provisional. La omisión de ocurrencias permanece separada.
- **D-12 §8.** La aprobación, entrega y devolución de préstamos B-17 siguen bloqueadas. Tampoco está decidida la distribución de funciones de M9 (alta del recurso por el Supervisor o un designado).
- **B-23 frente a B-09:** si el valor contractual debe ocultarse al Administrador.
- D-21, D-23 y D-25 siguen sin ratificar.

## 9. Riesgos restantes

- **Validación por bloques, no monolítica:** no detecta interferencias entre pruebas de bloques distintos.
- **M8:** la inconsistencia visual se corrigió, pero quién gestiona proyectos sigue pendiente de decisión (§8).
- **B-24:** superficies futuras de auditoría que no apliquen `ProyeccionAuditoriaEconomica`.
- **Interfaz no verificada en navegador:** los ajustes de §6 bis se comprobaron con pruebas Feature sobre el HTML renderizado, no con una revisión manual en navegador ni en móvil.

## 10. Certificaciones Percona 8.4 pendientes

- Reautorización con filas bloqueadas en las acciones operativas M5, M6 y M9 bajo concurrencia.
- Revocación inmediata de supervisión, asignación de proceso y designaciones económicas durante transacciones concurrentes.
- Rendimiento de `finanzasVisiblesPara` y de la proyección de auditoría con volumen real.
