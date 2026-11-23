# SIGO 1.0

Sistema Integral de Gestión Operativa. Aplicación Laravel para organizar áreas, operaciones, actividades y tareas, recursos y reservas, e incidencias y evidencias, con control de acceso, indicadores, informes PDF/Excel y trazabilidad.

## Estado del proyecto

Preparación del MVP en la rama `feature/sigo`. El repositorio contiene la base de Laravel y las migraciones iniciales; los módulos de SIGO todavía no están implementados. El entorno local existente abre en <http://127.0.0.1:8000> y sus migraciones ya se ejecutaron. No repetir la instalación sobre ese entorno.

La arquitectura general está aprobada y el alcance definitivo se ajusta a las instrucciones del usuario. Las 25 maquetas locales de Stitch son referencias visuales; sus datos, cifras, marcas, certificaciones e integraciones no son capacidades existentes.

## Organización definitiva

| Módulo | Nombre |
| --- | --- |
| M1 | Usuarios, roles y permisos |
| M2 | Áreas organizacionales |
| M3 | Operaciones |
| M4 | Actividades y tareas |
| M5 | Recursos y reservas |
| M6 | Incidencias y evidencias |
| M7 | Dashboard e indicadores |
| M8 | Informes PDF y Excel |

Notificaciones internas (pantalla 24) y bitácora de auditoría (25) son servicios transversales, con sus permisos y funcionalidades. El MVP conserva autenticación y cuatro roles; incluye tareas relacionadas, reservas con períodos/disponibilidad/conflictos/cancelación y al menos un informe real de operaciones en PDF y XLSX con filtros y permisos. CSV puede ofrecerse adicionalmente, sin sustituir esos formatos. Estas funciones están planificadas, aún no implementadas.

## Documentación

- [Convenciones de trabajo](AGENTS.md).
- [Arquitectura: ocho módulos, cuatro roles y relaciones](docs/ARQUITECTURA_SIGO.md).
- [Plan del MVP en cuatro semanas](docs/PLAN_DESARROLLO.md).
- [Mapa de las 25 pantallas](docs/MAPA_PANTALLAS.md).

## Requisitos locales

| Herramienta | Referencia del proyecto |
| --- | --- |
| PHP | **8.4.28** instalado en `C:\php84\php.exe`, confirmado por el usuario. `composer.json` declara `^8.2`; comprobar además los requisitos del lock con Composer al instalar. |
| Laravel | **12.70.0**, fijado actualmente en `composer.lock`. |
| Composer | Composer 2, usando `composer install` para respetar el lock. |
| Base de datos | SQLite; extensiones PHP `PDO`, `pdo_sqlite` y `sqlite3`. |
| Extensiones PHP | Ctype, cURL, DOM, Fileinfo, Filter, Hash, Mbstring, OpenSSL, PCRE, Session, Tokenizer y XML; validar con Composer. |
| Node.js y npm | Vite **7.3.8** en `package-lock.json` exige Node `^20.19.0` o `>=22.12.0`. Esta terminal tiene Node 20.19.0. |
| Frontend | Blade, Vite y Tailwind CSS 4, conforme a los archivos actuales. |
| Escritura local | `storage/` y `bootstrap/cache/` para el usuario que ejecuta PHP. |

**Ejecutable definido:** cuando una tarea autorizada requiera PHP, usar `& 'C:\php84\php.exe' ...` o anteponer `C:\php84` al PATH únicamente de esa sesión. Para que Composer y sus scripts usen la misma versión, aplicar el ajuste de sesión antes de invocarlos. No modificar PHP 8.2 ni el PATH global. La revisión documental no requiere ejecutar PHP ni cambiar el PATH.

## Instalación nueva en Windows / PowerShell

Estos pasos son exclusivamente para una copia nueva con una base vacía y una instalación autorizada. No se ejecutan durante esta revisión: no se instalan dependencias, modifican entornos ni ejecutan migraciones.

1. Obtener una copia del repositorio y situarse en su raíz, en `feature/sigo`. Verificar herramientas:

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

   `package-lock.json` debe acompañar al proyecto al versionarlo; se conserva versionable y no se añadió al índice durante la preparación. Si falta en una copia futura, recuperarlo de la entrega antes de usar `npm ci`.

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

   No utilizar `migrate:fresh`, `db:wipe` ni `--seed` sobre una instalación con datos. Aún no existe un aprovisionamiento de usuarios SIGO; no hay credenciales iniciales oficiales. El seeder del esqueleto no constituye un mecanismo de alta de administradores.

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

El correo `log` no envía mensajes. Cuando se implemente recuperación de contraseña, sus enlaces temporales se escribirán en los logs locales; no compartir esos archivos. No colocar secretos en variables `VITE_*`, pues pueden publicarse en el navegador. Los adjuntos operativos serán privados y no se requiere `storage:link` para este MVP.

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

En esta preparación solo corresponden comprobaciones estáticas de documentos, plantilla e ignorados; no se arrancó Laravel ni se ejecutaron pruebas que cargaran `.env` o accedieran a bases. El trabajo no incluye despliegues ni cambios en Oracle Cloud, Dploy, respaldos o Healthchecks. No hacer commits, pushes o merges sin autorización.
