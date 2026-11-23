# Convenciones de SIGO

## Contexto y alcance

SIGO es el Sistema Integral de Gestión Operativa. Leer `README.md`, `docs/ARQUITECTURA_SIGO.md`, `docs/PLAN_DESARROLLO.md` y el mapa de pantallas antes de implementar un módulo. La arquitectura general y los ocho módulos definitivos están aprobados; las reglas de detalle señaladas como propuestas deben concretarse al implementar. Los documentos no describen funcionalidad ya construida.

Trabajar en `feature/sigo` y comprobar rama y estado al comenzar. Respetar cambios previos del usuario. No hacer commits, pushes, merges, cambios de rama ni incorporar maquetas Stitch al índice sin autorización. Preferir archivos concretos a `git add .` cuando se autorice preparar una entrega.

En la revisión actual solo se permiten ajustes en `AGENTS.md`, los tres documentos de `docs/` y `README.md` si lo requiere la coherencia. No modificar lógica Laravel, instalar/actualizar dependencias, ejecutar migraciones ni alterar bases. No leer ni modificar el `.env` local, tampoco indirectamente mediante Artisan, Tinker, pruebas que arranquen la aplicación o scripts Composer que la carguen. Conservar también `.env.example` y las exclusiones existentes. No acceder a Oracle Cloud ni tocar Dploy, respaldos o Healthchecks. Las instrucciones explícitas posteriores del usuario definen el alcance de cada fase; no asumir autorización de despliegue por autorizar desarrollo.

PHP 8.4.28 está instalado en `C:\php84\php.exe`, según confirmación del usuario. Cuando una tarea autorizada requiera PHP, usar ese ejecutable explícitamente (`& 'C:\php84\php.exe' ...` en PowerShell) o anteponer `C:\php84` al PATH únicamente de la sesión. Aplicarlo también a herramientas PHP y scripts de Composer. No actualizar ni modificar PHP 8.2 ni el PATH global.

## Arquitectura

- Monolito modular Laravel 12: Blade, Tailwind y Vite; SQLite en desarrollo. Mantener MVC y las convenciones de Laravel. No introducir microservicios, SPA, repositorios genéricos ni dependencias sin necesidad concreta.
- Ocho módulos definitivos: M1 Usuarios, roles y permisos; M2 Áreas organizacionales; M3 Operaciones; M4 Actividades y tareas; M5 Recursos y reservas; M6 Incidencias y evidencias; M7 Dashboard e indicadores; M8 Informes PDF y Excel. Autenticación y perfil pertenecen a M1.
- Notificaciones internas y bitácora de auditoría son servicios transversales, con pantallas 24 y 25, permisos y funcionalidades propios; no son M8 ni módulos principales adicionales. Se construyen progresivamente desde M1.
- M4 conserva la relación operación → actividad → tareas, aunque inicialmente se use una lista simple de tareas. M5 incluye reservas con períodos, disponibilidad, conflictos y cancelación, además de asignación y liberación. M8 debe producir al menos un informe real de operaciones en PDF y XLSX con filtros y permisos; CSV es opcional y no sustituye ninguno de los dos formatos.
- Controladores pequeños: recibir solicitudes validadas, autorizar, invocar casos de uso y responder. Validar mediante Form Requests y autorizar mediante Policies/Gates en servidor, incluyendo búsquedas, contadores, archivos y exportaciones.
- Modelos Eloquent para persistencia y relaciones. Acciones de negocio en `app/Actions/<Modulo>/` cuando coordinen estados, entidades o transacciones. Consultas agregadas reutilizables en `app/Queries/<Modulo>/` cuando hagan falta. Crear carpetas al necesitarlas, sin estructura vacía preventiva.
- Formularios y componentes Blade reutilizables en `resources/views/`; assets en `resources/css` y `resources/js`. Usar rutas con nombre y redirecciones después de escrituras. Menú y rutas deben aplicar los mismos permisos.
- Transacciones para cambios con varias escrituras; auditoría coherente con el cambio confirmado. Entregar notificaciones después del commit. Evitar circularidad entre módulos usando relaciones explícitas y acciones con una responsabilidad.

## Programación

- UTF-8, LF y cuatro espacios conforme a `.editorconfig`; PHP con PSR-12/Laravel Pint. Tipos y retornos explícitos cuando aporten claridad, sin reformatear archivos ajenos al cambio.
- Español para dominio, interfaz, validaciones y documentación; conservar convenciones existentes del framework (`User`, `users`, `created_at`, `updated_at`, `password`). Clases de dominio singulares PascalCase (`Operacion`), métodos camelCase (`registrarAvance`), tablas y columnas snake_case (`operaciones`, `fecha_limite`). Identificadores sin tildes.
- No renombrar las tablas iniciales por razones estéticas. Estados y roles mediante enums respaldados por strings estables; etiquetas traducidas separadas. Usar códigos únicos de negocio, sin calcularlos con `count() + 1`.
- Usar `config()` en código de aplicación; reservar `env()` a `config/`. Actualizar `.env.example` con valores inocuos si se añade configuración. Nunca copiar valores del `.env` real.
- Usar Eloquent/Query Builder con parámetros, listas permitidas de filtros y ordenamientos, paginación y carga anticipada para evitar N+1. No concatenar entrada del usuario en SQL.
- Definir claves foráneas, índices y unicidad junto al modelo de datos. Desactivar catálogos referenciados en vez de borrar su historia. Una migración nueva requiere alcance autorizado y revisión antes de ejecutarla contra datos existentes.
- Fechas persistidas en UTC; presentación propuesta en `America/Tegucigalpa`, pendiente de implementar. No añadir `APP_TIMEZONE` a la plantilla como si funcionara: hoy `config/app.php` fija UTC.
- Reutilizar los locks con `composer install` y `npm ci`; no hacer actualizaciones masivas. `composer.lock` y `package-lock.json` son versionables.

## Seguridad

- Denegar por defecto. Un rol no basta: comprobar también área, asignación y estado activo. La selección de un ID ajeno nunca debe dar acceso por conocer su URL.
- Solo Administrador administra roles y altas. Evitar que un usuario cambie su propio rol o área desde Mi perfil. Proteger al último administrador activo e invalidar acceso de cuentas desactivadas.
- Usar hashing de contraseñas, sesiones, protección CSRF y recuperación con tokens de Laravel. Limitar intentos de autenticación y recuperación; regenerar sesión al ingresar y anularla al salir. No enviar contraseñas por correo ni registrar claves, tokens o cookies en logs/auditoría de negocio. Única excepción local de demostración: el transporte de correo `log` conserva enlaces temporales de recuperación en logs ignorados, que no deben compartirse ni usarse en producción.
- Permitir asignación masiva solo de atributos explícitos. Obtener actor, permisos y autor de registros de la sesión, no del formulario. Escapar salida Blade; no aceptar HTML sin saneamiento.
- Archivos privados: validar MIME, extensión permitida y tamaño; nombres generados; descarga autorizada; no ejecutar ni publicar contenido subido. Propuesta MVP: JPG, PNG y PDF hasta 10 MB, pendiente de ratificar con negocio.
- Registrar actor, acción, entidad, fecha, resultado y cambios permitidos. Excluir contraseñas, tokens, contenido de archivos y datos personales innecesarios. La bitácora no admite edición o eliminación desde la aplicación, incluso para Administrador; no prometer inmutabilidad criptográfica.
- Los informes PDF/XLSX y el CSV opcional conservan el mismo alcance de permisos y filtros que la consulta. Escapar contenido en PDF y escribir entrada no confiable como texto en XLSX/CSV para evitar fórmulas ejecutables. Autorizar generación y descarga; no exponer archivos generados como enlaces públicos. No incluir secretos en variables `VITE_*` ni en maquetas de demostración.
- No incorporar SSO, SMS, telemetría, servicios cloud o paquetes de seguridad por sugerencias decorativas de Stitch. Los mecanismos nuevos requieren necesidad y alcance definidos.

## Pruebas y entrega

- Ajustar la validación al cambio. Para documentación e ignorados bastan comprobaciones estáticas; no ejecutar Laravel ni migraciones por rutina.
- Para desarrollo autorizado, pruebas Unit de reglas y Feature de rutas, validación, Policies y transiciones. Cubrir acceso permitido y denegado de los cuatro roles, cruces entre áreas, manipulación de IDs, usuarios inactivos, recuperación y cargas de archivos cuando correspondan.
- `phpunit.xml` configura SQLite `:memory:`. Verificar que no haya variables exportadas o caché de configuración que impidan ese aislamiento. No usar la base local ni credenciales reales en pruebas; usar factories y almacenamiento/correo simulados. No ejecutar pruebas que arranquen Laravel mientras esté prohibido cargar `.env`.
- Casos esenciales del dominio: tareas vinculadas a su actividad, cierre con tareas pendientes, fechas inválidas, transición ilegal, reservas solapadas, disponibilidad por cantidad, cancelación que libera capacidad sin borrar historia, rollback y consistencia de auditoría. Probar concurrencia al implementar reservas/asignaciones; SQLite no sustituye la validación del futuro motor de producción.
- M8 requiere verificar PDF y XLSX reales: filtros, permisos, equivalencia de filas/totales, exportación vacía, caracteres españoles, tipos de celdas y protección frente a fórmulas. Inspeccionar paginación y legibilidad del PDF y abrir el XLSX con una herramienta compatible; una respuesta HTTP correcta o renombrar un CSV no basta.
- Ejecutar primero pruebas afectadas; ampliar solo si el alcance lo justifica. Usar `vendor/bin/pint --test`, `npm run build` y `git diff --check` cuando proceda. No actualizar snapshots o pruebas solo para ocultar errores.
- Verificar interfaz con teclado, errores asociados a campos, estados vacíos, confirmaciones, paginación y móvil; Stitch es referencia, no garantía de accesibilidad ni comportamiento.
- Antes de entregar: revisar diff, rama, `git status --short`, archivos ignorados sensibles y documentos afectados. Informar cambios, comprobaciones, limitaciones y pendientes sin afirmar que se probaron servicios no ejecutados.
