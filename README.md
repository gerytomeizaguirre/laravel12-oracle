# SIGO — Operaciones, Mantenimiento y Proyectos

**Sistema Integral de Gestión de Operaciones, Mantenimiento y Proyectos.** Monolito Laravel para configurar procesos, planificar y ejecutar trabajos, mantener activos, atender tickets, gestionar proyectos y controlar presupuesto, gastos y pagos.

## Estado del proyecto y alcance actual

Rama de trabajo: `feature/sigo-redisenio`. M1–M4 del sistema anterior están implementados y validados según el usuario; se conservan autenticación, usuarios, áreas, operaciones, actividades, tareas y evidencias. Recursos y reservas están preservados como implementación preliminar para el nuevo M9, pendientes de revisión funcional final. No se ha repetido esa validación durante esta entrega documental.

Referencias verificadas en el historial: `87c949b` (M4 anterior), `ee80efc` (resguardo preliminar de recursos/reservas) y `21fb41e` (documentación anterior a esta reconciliación). Los once módulos son la estructura objetivo adoptada, no once módulos terminados. El entorno local existente no debe reinstalarse ni migrarse por seguir esta guía.

F1.1 incorpora procesos y subáreas dinámicos, separados de áreas administrativas, con acceso explícito y auditoría. F1.2 incorpora el nuevo M3: tipos de activo configurables, su aplicabilidad por proceso y activos individuales con proceso obligatorio, subárea opcional, estado técnico y habilitación administrativa (aplicada localmente por el usuario). F1.3 incorpora el catálogo M4: plantillas de actividad versionadas con criterios de cumplimiento, evidencia y periodicidad estructurada (bajo demanda, cada N días/semanas/meses/años, cada N horas de funcionamiento o combinada), y aplicabilidad por proceso, subárea, tipo de activo o activo individual; su migración aditiva queda pendiente de revisión y aplicación local. No genera órdenes ni fechas, no registra lecturas de horómetro y no incluye mantenimientos ni módulos posteriores. F1.4 incorpora la navegación «¿Qué va a trabajar hoy?» (proceso → subárea opcional → activo opcional → actividad o descripción → acción) como pantalla inicial, sin migraciones ni escrituras de negocio; está pendiente de validación. Se conservan `.env`, datos locales, infraestructura y maquetas; no hacer commits, pushes, merges ni cambios de rama sin autorización.

## Arquitectura objetivo de once módulos

| Módulo nuevo | Nombre | Base reutilizable |
| --- | --- | --- |
| M1 | Usuarios, roles y permisos | M1 anterior; cuatro roles fijos, autenticación y perfil |
| M2 | Organización, procesos y subáreas | áreas del M2 anterior + procesos y subáreas nuevos |
| M3 | Activos y equipos | Dominio nuevo; tipos y activos individuales |
| M4 | Catálogo de actividades y planificación periódica | Plantillas y reglas nuevas; no sustituye actividades ejecutadas |
| M5 | Órdenes de trabajo y ejecución | M3–M4 anteriores: operaciones, actividades y tareas |
| M6 | Mantenimientos | Planes, ocurrencias e intervenciones nuevos; ejecución en M5 |
| M7 | Tickets e incidencias | Dominio nuevo; referencia visual del M6 anterior |
| M8 | Proyectos y contratos | Proyectos internos/externos/mixtos, ejecutores y entregables |
| M9 | Recursos y reservas | Implementación preliminar del M5 anterior |
| M10 | Presupuestos, gastos y pagos | Dominio nuevo; gasto y pago separados |
| M11 | Dashboard e informes | Antiguos M7–M8 planificados; PDF y XLSX reales |

Auditoría, notificaciones, documentos y seguridad son transversales. El despacho **Proceso → Subárea opcional → Activo opcional → Actividad → Acción** es navegación, no otro módulo. Se conservan los nombres de tablas existentes; la numeración nueva no obliga a renombrar código ni migraciones históricas.

## Documentación y diseños

- [Convenciones y límites de trabajo](AGENTS.md).
- [Arquitectura, relaciones y equivalencias](docs/ARQUITECTURA_SIGO.md).
- [Requerimientos, trazabilidad académica y decisiones D-01–D-12](docs/REQUERIMIENTOS_SIGO.md).
- [Plan incremental y primera fase técnica F1](docs/PLAN_DESARROLLO.md).
- [Mapa de diseños reales, parciales y faltantes](docs/MAPA_PANTALLAS.md).

Stitch contiene **21 pares HTML/PNG nuevos**, **25 anteriores en `old/`** y `sigo_enterprise/DESIGN.md`. Son referencias locales ignoradas por Git. El PNG de M5 corresponde visualmente a M3; las maquetas no prueban backend, integración, autorizaciones ni funcionamiento offline. `docs/olds/` conserva documentación histórica y no rige la arquitectura nueva.

## Requisitos locales

| Herramienta | Referencia del proyecto |
| --- | --- |
| PHP | **8.4.28** instalado en `C:\php84\php.exe`, confirmado por el usuario. `composer.json` declara `^8.2`; comprobar además los requisitos del lock con Composer al instalar. |
| Laravel | **12.70.0**, fijado actualmente en `composer.lock`. |
| Composer | Composer 2, usando `composer install` para respetar el lock. |
| Base de datos | SQLite; extensiones PHP `PDO`, `pdo_sqlite` y `sqlite3`. |
| Extensiones PHP | Ctype, cURL, DOM, Fileinfo, Filter, Hash, Mbstring, OpenSSL, PCRE, Session, Tokenizer y XML; validar con Composer. |
| Node.js y npm | Vite **7.3.8** en `package-lock.json` exige Node `^20.19.0` o `>=22.12.0`. Comprobar la versión de la terminal durante una instalación autorizada. |
| Frontend | Blade, Vite y Tailwind CSS 4, conforme a los archivos actuales. |
| Escritura local | `storage/` y `bootstrap/cache/` para el usuario que ejecuta PHP. |

**Ejecutable definido:** cuando una tarea autorizada requiera PHP, usar `& 'C:\php84\php.exe' ...` o anteponer `C:\php84` al PATH únicamente de esa sesión. Para que Composer y sus scripts usen la misma versión, aplicar el ajuste de sesión antes de invocarlos. No modificar PHP 8.2 ni el PATH global. La revisión documental no requiere ejecutar PHP ni cambiar el PATH.

## Instalación nueva en Windows / PowerShell

Estos pasos son exclusivamente para una copia nueva con una base vacía y una instalación autorizada. No se ejecutan durante esta revisión: no se instalan dependencias, modifican entornos ni ejecutan migraciones.

1. Obtener una copia del repositorio y situarse en su raíz, en `feature/sigo-redisenio`. Verificar herramientas sin cambiar de rama automáticamente:

   ```powershell
   git branch --show-current
   $env:Path = 'C:\php84;' + $env:Path
   & 'C:\php84\php.exe' --version
   composer --version
   node --version
   npm --version
   ```

2. Crear la configuración solo si no existe. El ejemplo no contiene claves ni credenciales:

   ```powershell
   if (!(Test-Path -LiteralPath .env)) {
       Copy-Item -LiteralPath .env.example -Destination .env
   }
   ```

   En una instalación existente conservar su `.env`; no sustituirlo por el ejemplo. El ejemplo usa SQLite, sesiones y caché en archivos, cola síncrona y correo escrito en el log local. No requiere servicios externos. `DB_DATABASE` se omite para utilizar `database/database.sqlite`, la ruta predeterminada de `config/database.php`.

3. Instalar las versiones fijadas y comprobar la plataforma:

   ```powershell
   composer install
   composer check-platform-reqs
   npm ci
   ```

   `package-lock.json` debe acompañar al proyecto. Si falta en una copia futura, recuperar el lock de la entrega antes de usar `npm ci`; no actualizar versiones para suplirlo.

4. Solo en esta instalación nueva, generar su clave y crear SQLite sin sobrescribir archivos:

   ```powershell
   & 'C:\php84\php.exe' artisan key:generate
   if (!(Test-Path -LiteralPath database/database.sqlite)) {
       New-Item -ItemType File -Path database/database.sqlite | Out-Null
   }
   ```

5. Solo sobre la base nueva destinada a esta instalación, ejecutar las migraciones:

   ```powershell
   & 'C:\php84\php.exe' artisan migrate
   ```

   No utilizar `migrate:fresh`, `db:wipe` ni `--seed` sobre una instalación con datos. Existe el comando interactivo para crear el primer administrador sin credenciales predeterminadas:

   ```powershell
   & 'C:\php84\php.exe' artisan sigo:crear-administrador
   ```

   Este comando escribe una cuenta y solo corresponde a la copia nueva autorizada. No se ejecuta en esta preparación; conservar usuarios existentes. Las migraciones futuras sobre datos poblados requieren el procedimiento compatible del plan y autorización específica.

6. Abrir dos terminales en la raíz:

   ```powershell
   & 'C:\php84\php.exe' artisan serve --host=127.0.0.1 --port=8000
   ```

   ```powershell
   npm run dev
   ```

   Abrir <http://127.0.0.1:8000>. Para comprobar la compilación de assets: `npm run build`. Detener el servidor Vite al probar los assets compilados.

Se indican comandos separados para Windows: el script actual `composer dev` incluye Pail, que requiere PCNTL, normalmente no disponible en PHP nativo de Windows. No usar `composer run setup` sobre el entorno existente: incluye generación de clave y `migrate --force`.

## Configuración y seguridad

`.env.example` es una plantilla local: `APP_KEY` queda vacía y se genera por instalación; `APP_DEBUG=false` evita mostrar detalles por defecto. `SESSION_SECURE_COOKIE=false` permite HTTP en loopback; una futura instalación HTTPS deberá habilitarla. La plantilla no constituye una configuración de producción.

El correo `log` no envía mensajes. La recuperación existente escribe enlaces temporales en los logs cuando utiliza ese transporte; no compartir esos archivos. No colocar secretos en variables `VITE_*`, pues pueden publicarse en el navegador. Los adjuntos operativos usan almacenamiento privado y no se requiere `storage:link` para este MVP.

Git excluye entornos locales, claves, SQLite y sus archivos auxiliares, dependencias, compilaciones, cachés, sesiones, logs y archivos subidos. Los `.gitignore` interiores conservan los directorios necesarios en instalaciones nuevas. Las maquetas de `stitch_sigo_operations_management_ui/` quedan como referencia local ignorada; no se incorporan automáticamente al repositorio.

## Validación aislada de F1.1

Ejecutar PHPUnit directamente con PHP 8.4. `tests/bootstrap.php` fija configuración/cachés aislados y `tests/TestCase.php` usa un directorio de entorno inexistente, SQLite `:memory:`, correo/sesiones/caché en memoria y disco de pruebas. No carga `.env` ni la base local. No sustituir este comando por `artisan test` cuando se prohíba leer `.env`.

```powershell
& 'C:\php84\php.exe' vendor/bin/phpunit
& 'C:\php84\php.exe' vendor/bin/pint --test
git diff --check
git status --short
```

Compilar Vite con la misma configuración/plugins/entradas, redirigiendo su carga de entorno y la del plugin Laravel a un directorio que debe permanecer inexistente:

```powershell
@'
import { build } from 'vite';
import { existsSync } from 'node:fs';
import { resolve } from 'node:path';
const envDir = resolve('tests/entorno-no-utilizable');
if (existsSync(envDir)) throw new Error('El directorio de entorno debe permanecer inexistente.');
await build({ envDir });
'@ | node --input-type=module
```

Esto no cambia `.env` ni `vite.config.js`; genera assets ignorados en `public/build`. El build habitual puede leer `.env` mediante Vite/plugin y no corresponde cuando se prohíbe esa lectura.

## Aplicar F1.1 y validar localmente, después de revisión

**No se ejecutó este procedimiento sobre la base local.** Confirmar rama, tener migraciones previas M1/M2 instaladas y revisar `database/migrations/2026_11_29_000001_crear_procesos_y_subareas.php`. El responsable debe verificar una copia consistente y un procedimiento de recuperación antes de modificar datos existentes; esta entrega no crea ni toca respaldos.

La migración crea solo `procesos`, `subareas` y `proceso_usuario`, sin modificar filas/columnas anteriores ni asignar procesos ficticios. Revisar códigos permanentes, responsables opcionales supervisores activos y efectos de inactivación descritos en arquitectura. Área opcional y acceso explícito ya fueron confirmados; no queda otra decisión bloqueante de esquema para F1.1. Permisos económicos, externos y offline siguen pendientes para fases posteriores.

En la instalación autorizada, verificar que `sqlite` apunta al archivo local esperado, sin divulgar su configuración. Estos comandos sí arrancan la configuración local: ejecutarlos solo después de revisar el destino y autorizar la aplicación.

```powershell
& 'C:\php84\php.exe' artisan migrate:status --database=sqlite
& 'C:\php84\php.exe' artisan migrate --database=sqlite --path=database/migrations/2026_11_29_000001_crear_procesos_y_subareas.php --pretend
& 'C:\php84\php.exe' artisan migrate --database=sqlite --path=database/migrations/2026_11_29_000001_crear_procesos_y_subareas.php
```

No ejecutar `fresh`, `refresh`, `db:wipe`, seeds ni rollback sobre datos poblados. `down()` elimina las tablas nuevas y sus datos: su prueba en memoria demuestra reversibilidad estructural, no recuperación de información. No aplicar pendientes de recursos u otros módulos por rutina.

Validar con cuentas locales existentes y datos de prueba autorizados:

1. Como Administrador, abrir **Organización → Procesos y subáreas**. Crear proceso sin área ni subáreas y otro relacionado con un área activa. Verificar que no cambia el área de cuentas/operaciones.
2. Crear/editar subáreas, probar código repetido dentro del proceso, filtros y estados. El código puede repetirse en otro proceso. Código y padre no se editan después del alta.
3. En **Gestionar accesos**, conceder consulta a Supervisor, Operador y Auditor. Deben ver solo lo asignado y no administrar, tampoco mediante URLs directas. Área y responsabilidad no conceden acceso.
4. Revocar acceso y comprobar denegación inmediata. Desactivar proceso/subárea: conservar ficha/historial y excluir selecciones futuras. Reactivar el proceso no cambia estados propios de subáreas.
5. Revisar historial como Administrador/Auditor autorizado; teclado, errores, confirmaciones, vacíos y móvil. Conservar comportamiento de usuarios, áreas, operaciones, actividades y recursos anteriores.

Rutas nuevas: `GET/POST /procesos`, `GET /procesos/crear`, `GET/PUT /procesos/{proceso}`, `GET /procesos/{proceso}/editar`, `PATCH .../activar` y `.../desactivar`. Subáreas bajo `/procesos/{proceso}/subareas`: crear, registrar, consultar, editar, actualizar y cambiar estado; listado paginado en la ficha del proceso. Accesos: `GET/POST /procesos/{proceso}/accesos` y `PATCH /procesos/{proceso}/accesos/{usuario}/revocar`. Todas requieren autenticación, cuenta activa y autorización; no hay eliminación.

Percona MySQL 8.4 es objetivo de compatibilidad, sin ejecución en ese motor durante esta entrega. No se incluyen despliegues ni cambios de Oracle Cloud, Dploy, respaldos o Healthchecks.

## Aplicar F1.2 y validar localmente, después de revisión

**No se ejecutó sobre la base local.** Requiere F1.1 instalada. La migración `database/migrations/2026_11_30_000001_crear_tipos_activo_y_activos.php` crea solo `tipos_activo`, `proceso_tipo_activo` y `activos`; no modifica procesos, subáreas, operaciones ni recursos, ni crea activos a partir de recursos. Mismas precauciones que F1.1: copia y recuperación verificadas por el responsable, `--pretend` antes de aplicar y nunca `fresh`, `refresh`, `db:wipe` ni rollback sobre datos poblados.

```powershell
& 'C:\php84\php.exe' artisan migrate --database=sqlite --path=database/migrations/2026_11_30_000001_crear_tipos_activo_y_activos.php --pretend
& 'C:\php84\php.exe' artisan migrate --database=sqlite --path=database/migrations/2026_11_30_000001_crear_tipos_activo_y_activos.php
```

Recorrido sugerido con datos de prueba autorizados:

1. Como Administrador, en **Activos y equipos → Tipos de activo**, crear tipos (p. ej. `GEN` Generadores, `AA` Aires acondicionados) y habilitarlos en los procesos donde se usarán desde la ficha del tipo.
2. En **Activos y equipos**, registrar un activo en un proceso sin subáreas y otro con subárea. Comprobar que el formulario solo ofrece subáreas del proceso elegido y tipos habilitados en él, y que marca/modelo/serie son opcionales.
3. Repetir un código (rechazo), intentar cambiar el código al editar (rechazo) y marcar un equipo como «Averiado»: debe seguir activo en el catálogo.
4. Desactivar el proceso o la subárea de un activo: la ficha se conserva y no se puede reactivar el activo hasta reactivar su proceso/subárea. Desactivar un tipo: los activos existentes lo conservan, pero no se acepta en altas nuevas. Retirar un tipo de un proceso se rechaza mientras exista algún activo (habilitado o inactivo) con esa combinación; sin dependientes, se retira y deja de ofrecerse.
5. Con un Supervisor/Operador/Auditor asignado a un proceso: ve solo los activos de ese proceso, no edita; sin asignación (aunque sea responsable del activo) recibe 403. El historial solo aparece para Administrador y Auditor asignado.

Rutas nuevas: `/activos` (listado, `crear`, `{activo}`, `{activo}/editar`, `PUT`, `PATCH .../activar|desactivar`) y `/tipos-activo` (las mismas acciones más `POST /tipos-activo/{tipo}/procesos` y `PATCH /tipos-activo/{tipo}/procesos/{proceso}/retirar`). Sin eliminación.

## Aplicar F1.3 y validar localmente, después de revisión

**No se ejecutó sobre la base local.** Requiere F1.1 y F1.2 instaladas. La migración `database/migrations/2026_12_01_000001_crear_catalogo_actividades.php` crea solo `catalogo_actividades`, `versiones_catalogo_actividad`, `criterios_version_actividad` y `aplicaciones_catalogo`; no modifica `operaciones`, `actividades`, `tareas`, `actividad_notas`, `evidencias`, procesos, activos ni recursos, ni crea plantillas a partir de actividades ejecutadas. Mismas precauciones: copia verificada, `--pretend` antes de aplicar y nunca `fresh`, `refresh`, `db:wipe` ni rollback sobre datos poblados.

```powershell
& 'C:\php84\php.exe' artisan migrate --database=sqlite --path=database/migrations/2026_12_01_000001_crear_catalogo_actividades.php --pretend
& 'C:\php84\php.exe' artisan migrate --database=sqlite --path=database/migrations/2026_12_01_000001_crear_catalogo_actividades.php
```

Recorrido sugerido con datos de prueba autorizados:

1. Como Administrador, en **Planificación → Catálogo de actividades**, crear una plantilla bajo demanda («Limpieza general»), una por tiempo («Inspección visual», cada 3 meses, con evidencia) y una combinada («Mantenimiento preventivo», cada 6 meses o 1.000 h). La combinada exige elegir «lo que ocurra primero» o «independientes».
2. Probar intervalos 0, negativos, decimales o sin unidad (rechazo), un código repetido (rechazo) y la ausencia de criterios (rechazo).
3. Editar una plantilla: se publica la versión 2 y la versión 1 sigue consultable sin cambios. Guardar sin cambios no crea versión.
4. En la ficha, agregar reglas por proceso, subárea, tipo de activo (solo tipos habilitados en el proceso) y activo. En el listado, filtrar por proceso → subárea → tipo → activo y comprobar la combinación acumulativa.
5. Retirar y reactivar una regla (misma fila), desactivar la plantilla (se conserva, deja de ofrecerse y no admite reglas nuevas) e intentar retirar de un proceso un tipo con reglas vigentes o mover a otro proceso un activo con reglas propias (ambos rechazados).
6. Con Supervisor/Operador/Auditor asignado: ve solo plantillas con reglas en sus procesos y no edita; el historial solo aparece para Administrador y Auditor.

Rutas nuevas bajo `/catalogo-actividades`: listado, `crear`, `POST`, `{plantilla}`, `{plantilla}/versiones/{numero}`, `{plantilla}/editar`, `PUT`, `PATCH .../activar|desactivar`, `POST {plantilla}/aplicaciones` y `PATCH {plantilla}/aplicaciones/{aplicacion}/retirar|reactivar`. Sin eliminación.

## Validar F1.4 localmente

F1.4 **no tiene migraciones**: solo requiere F1.1–F1.3 instaladas. Tras iniciar sesión se abre **Inicio → ¿Qué va a trabajar hoy?** (`/despacho`). Recorrido sugerido:

1. Administrador: elegir un proceso con subáreas, luego «Directamente sobre el proceso» o una subárea, un activo (comprobar que un averiado aparece y uno inactivo no) o «Continuar sin activo», y una plantilla aplicable o «Trabajo sin plantilla» con descripción.
2. Comprobar que las plantillas con varias reglas aparecen una vez y que cambiar el proceso, la subárea o el activo reinicia los pasos posteriores (resumen lateral).
3. Elegir un proceso sin subáreas activas: el paso de subárea se omite.
4. En el paso de acción, abrir las consultas disponibles; las acciones futuras aparecen deshabilitadas como «Próximamente».
5. Con un usuario de otro rol asignado a un proceso: solo ve ese proceso y no ve los historiales (salvo Auditor). Revocar su acceso desde el Administrador y recargar: la selección se reinicia sin mostrar nombres.

La selección se guarda solo en la sesión y no crea órdenes, mantenimientos, tickets, proyectos ni registros de auditoría (desde M5.2, la orden se crea solo al confirmar su formulario). Rutas: `GET /despacho`, `POST /despacho` y `POST /despacho/reiniciar`.

## Aplicar M5.1 y validar localmente, después de revisión

**No se ejecutó sobre la base local.** La migración `database/migrations/2026_12_02_000001_vincular_ordenes_con_contexto_y_catalogo.php` solo añade columnas anulables a `operaciones` (proceso, subárea, activo) y `actividades` (plantilla y versión del catálogo), índices únicos compuestos en `subareas`, `activos` y `versiones_catalogo_actividad`, y sus claves foráneas. En SQLite, añadir claves foráneas reconstruye `operaciones` y `actividades` conservando filas e IDs (comprobado en memoria). Mismas precauciones: copia verificada, `--pretend` y nunca `fresh`, `refresh`, `db:wipe` ni rollback sobre datos poblados.

```powershell
& 'C:\php84\php.exe' artisan migrate --database=sqlite --path=database/migrations/2026_12_02_000001_vincular_ordenes_con_contexto_y_catalogo.php --pretend
& 'C:\php84\php.exe' artisan migrate --database=sqlite --path=database/migrations/2026_12_02_000001_vincular_ordenes_con_contexto_y_catalogo.php
```

M5.1 no cambia pantallas: las órdenes y actividades existentes siguen funcionando sin contexto ni plantilla. Contrato en arquitectura §14.

## Aplicar M5.2 y validar localmente, después de revisión

**No se ejecutó sobre la base local.** Requiere M5.1 aplicada. La migración `database/migrations/2026_12_09_000001_agregar_token_envio_a_ordenes_y_actividades.php` solo añade `token_envio` (anulable, con índice único) a `operaciones` y `actividades`. Los registros existentes quedan en NULL. Se aplican las mismas precauciones que en M5.1.

```powershell
& 'C:\php84\php.exe' artisan migrate --database=sqlite --path=database/migrations/2026_12_09_000001_agregar_token_envio_a_ordenes_y_actividades.php --pretend
& 'C:\php84\php.exe' artisan migrate --database=sqlite --path=database/migrations/2026_12_09_000001_agregar_token_envio_a_ordenes_y_actividades.php
```

Validación manual sugerida:
1. Como Supervisor asignado al proceso y a cargo de su área, recorrer el despacho hasta el paso de acción y abrir «Crear orden de trabajo». Revisar los datos precargados y guardar. Con plantilla, continuar en el registro de la actividad (criterios como referencia) y confirmar que la ficha muestra contexto, plantilla y versión.
2. Repetir sin subárea ni activo y con descripción libre: se precarga solo la descripción.
3. Como Operador o Auditor, la acción no aparece y `/operaciones/crear` responde 403.
4. Revocar la asignación del Supervisor al proceso: deja de ver y gestionar esa orden, pero conserva las órdenes sin proceso de su área.

Antes de aplicar M5.2 sobre datos reales, revisar las órdenes con proceso cuyo supervisor no tenga asignado ese proceso (perdería el acceso) y las actividades cuyo responsable tampoco lo tenga. Contrato en arquitectura §15.

## Aplicar M5.3 y validar localmente, después de revisión

**No se ejecutó sobre la base local.** Requiere M5.2 aplicada. La migración `database/migrations/2026_12_16_000001_crear_autorizaciones_de_ordenes.php` solo crea `aprobadores_area` y `solicitudes_autorizacion`; no altera `operaciones` ni `actividades`. Su `down()` se detiene si las tablas tienen filas. Se probó sobre una copia temporal de SQLite con datos de M5.2: se conservaron las 27 tablas y sus 90 filas, sin errores de claves foráneas.

```powershell
& 'C:\php84\php.exe' artisan migrate --database=sqlite --path=database/migrations/2026_12_16_000001_crear_autorizaciones_de_ordenes.php --pretend
& 'C:\php84\php.exe' artisan migrate --database=sqlite --path=database/migrations/2026_12_16_000001_crear_autorizaciones_de_ordenes.php
```

Efecto sobre órdenes existentes:
- las órdenes en ejecución o en revisión sin solicitudes quedan «Sin control de autorización» y siguen funcionando como antes;
- las órdenes planificadas necesitan una autorización técnica aprobada para iniciar.

Después de aplicarla, designar aprobadores: el Administrador entra en la ficha del área y usa «Designar aprobador técnico» sobre un supervisor del área.

Validación manual sugerida:
1. Como Supervisor a cargo, planificar la orden (actividades con responsable dentro del período) y usar «Enviar a autorización». «Iniciar ejecución» queda deshabilitado con el motivo.
2. Como otro Supervisor designado, con acceso al proceso, devolver con motivo. Corregir, reenviar y aprobar. La orden ya puede iniciar.
3. Cambiar el período o una actividad tras aprobar: la autorización queda desactualizada y se bloquean el avance y el envío a revisión hasta reautorizar.
4. Administrador, Auditor, Operador y el propio solicitante no ven el formulario de decisión; si lo envían a mano, el servidor lo rechaza.

Contrato en arquitectura §16.