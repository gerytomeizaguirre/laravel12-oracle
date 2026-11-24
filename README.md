# SIGO — Operaciones, Mantenimiento y Proyectos

**Sistema Integral de Gestión de Operaciones, Mantenimiento y Proyectos.** Monolito Laravel para configurar procesos, planificar y ejecutar trabajos, mantener activos, atender tickets, gestionar proyectos y controlar presupuesto, gastos y pagos.

## Estado del proyecto y alcance actual

Rama de trabajo: `feature/sigo-redisenio`. M1–M4 del sistema anterior están implementados y validados según el usuario; se conservan autenticación, usuarios, áreas, operaciones, actividades, tareas y evidencias. Recursos y reservas están preservados como implementación preliminar para el nuevo M9, pendientes de revisión funcional final. No se ha repetido esa validación durante esta entrega documental.

Referencias verificadas en el historial: `87c949b` (M4 anterior), `ee80efc` (resguardo preliminar de recursos/reservas) y `21fb41e` (documentación anterior a esta reconciliación). Los once módulos son la estructura objetivo adoptada, no once módulos terminados. El entorno local existente no debe reinstalarse ni migrarse por seguir esta guía.

La tarea actual autoriza únicamente seis documentos; no cambia aplicación, dependencias, migraciones, `.env`, bases, infraestructura ni maquetas. La primera fase F1 queda preparada en el plan y requiere revisión antes de desarrollar. No hacer commits, pushes, merges ni cambios de rama sin autorización.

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

## Validación durante el desarrollo

Para cambios funcionales futuros, usar las pruebas de `tests/Unit` y `tests/Feature`. `phpunit.xml` define SQLite `:memory:`, correo y sesiones en memoria, caché `array` y cola síncrona. Antes de lanzar pruebas, comprobar que las variables exportadas por la terminal y una configuración cacheada no sustituyan ese aislamiento. Laravel puede cargar `.env` al arrancar: no ejecutar Artisan o pruebas de aplicación cuando la tarea prohíba leerlo.

```powershell
& 'C:\php84\php.exe' artisan test
& 'C:\php84\php.exe' vendor/bin/pint --test
npm run build
git diff --check
git status --short
```

En esta preparación solo corresponden comprobaciones estáticas de los seis documentos autorizados; no se arrancó Laravel ni se ejecutaron pruebas que cargaran `.env` o accedieran a bases. El trabajo no incluye despliegues ni cambios en Oracle Cloud, Dploy, respaldos o Healthchecks. No hacer commits, pushes o merges sin autorización.
