# E2.2 — Preparación del laboratorio Percona 8.4

Esta configuración **no inicia servicios** ni crea una base. Solo E2.2, con
autorización posterior, podrá ejecutarla. No usar la base `sigo`, `.env`,
volúmenes de la aplicación ni credenciales existentes.

## Identidad y recursos

| Recurso | Identidad reservada |
|---|---|
| Imagen | `percona/percona-server:8.4.11-12` (fijar digest de la arquitectura al descargar) |
| Proyecto Compose | `sigo-e22a-percona84` |
| Contenedor | `sigo-e22a-percona84` |
| Puerto publicado | `127.0.0.1:13384` exclusivamente; puerto interno `3306` |
| Base temporal | `sigo_e22a_cert`, nunca `sigo` |
| Usuario | `sigo_e22a_user`, limitado a la base temporal; comprobar `SHOW GRANTS` |
| Datos y red | `sigo-e22a-percona84_datos_e22a` y red propia del proyecto |

Reservar capacidad local para la imagen, el volumen desechable, InnoDB y dos
o más conexiones simultáneas; medir memoria y espacio antes de iniciar. No
reutilizar otros contenedores o volúmenes. La publicación en loopback limita
el acceso de red; no sustituye las comprobaciones de identidad SQL.

Las dos contraseñas se crearán **fuera del repositorio** en un archivo temporal
de acceso restringido, con los nombres `E22A_ROOT_PASSWORD` y
`E22A_USER_PASSWORD`. No escribir contraseñas literales en esta configuración,
historial de PowerShell, informes ni logs. Pasar ese archivo mediante
`docker compose --env-file <ruta-temporal-externa>`, con
`COMPOSE_DISABLE_ENV_FILE=1`; no invocar Compose desde el proyecto sin esas
opciones, pues podría buscar un `.env` local. El archivo temporal se elimina
al concluir el laboratorio tras verificar su ruta. El usuario de pruebas no
debe tener privilegios globales. La cuenta root del contenedor se reserva para
la comprobación inicial y no se configura en Laravel.

## Barrera previa a cualquier migración

E2.2 debe fallar de forma cerrada si alguna condición no se cumple:

1. Confirmar nombre de proyecto, archivo Compose, imagen y digest descargado;
   comprobar que el puerto `13384` no pertenece a otro servicio.
2. Confirmar `127.0.0.1:13384` y `sigo_e22a_cert` desde una conexión PDO MySQL
   independiente; rechazar hostname, puerto o nombre distinto, incluido `sigo`.
3. Consultar `SELECT VERSION(), @@hostname, @@port, DATABASE(), CURRENT_USER(),
   @@transaction_isolation, @@session.time_zone, @@sql_mode` y conservar el
   resultado de la sesión utilizada por la prueba.
4. Comprobar `SHOW GRANTS FOR CURRENT_USER()` y negar privilegios fuera de
   `sigo_e22a_cert` (además de los mínimos de sesión). Verificar que las tablas
   de usuario de la base estén vacías antes de la primera migración.
5. Comprobar con PHP 8.4 que el DSN es `mysql:host=127.0.0.1;port=13384;
   dbname=sigo_e22a_cert`, `pdo_mysql` está cargado y no existe configuración
   Laravel cacheada en el arnés.
6. Aislar Laravel con un bootstrap específico: bloquear lectura de Dotenv,
   fijar la conexión en memoria del proceso de prueba y usar discos, correo,
   sesión y caché temporales. No editar `tests/bootstrap.php` ni
   `tests/TestCase.php` para sustituir SQLite: ambos fijan SQLite en memoria.
7. Comparar hash de `database/database.sqlite` e inventario de
   `storage/app/private` antes de escribir. Si falla cualquier comprobación,
   no ejecutar migraciones, rollback ni pruebas.

No usar `migrate:fresh`. Una falla de DDL MySQL puede dejar cambios parciales:
registrar el estado, detener esa ejecución y reiniciar únicamente la base
desechable después de volver a verificar su identidad.

## Secuencia autorizable para E2.2

- **A. Esquema:** migrar desde cero y examinar `SHOW CREATE TABLE`,
  `information_schema` e índices; probar FK simples/compuestas, `CHECK`,
  `UNIQUE` nullable, triggers, colación, `DATE`/`DATETIME`/`TIMESTAMP`,
  `DECIMAL` y JSON. Contrastar las 50 migraciones en orden.
- **B. Integridad:** forzar rollback y escrituras inválidas en autorizaciones,
  presupuestos, compromisos, gastos, pagos, reservas, ocurrencias y solicitudes
  de cierre. Comparar auditoría e historia antes y después.
- **C. Concurrencia:** C1 reserva, C2 autorización, C3 compromisos, C4 pagos,
  C5 ocurrencia y C6 solicitud de cierre. Usar conexiones independientes,
  barreras explícitas para solapar transacciones y registrar ambos resultados,
  esperas, SQLSTATE, deadlocks y estado final. No contar ejecuciones secuenciales.
- **D. Integración:** construir un arnés MySQL aislado; ejecutar primero pruebas
  compatibles y después M1–M11, Dashboard, calendario, notificaciones,
  PDF/XLSX, tendencias, permisos y aislamiento. La suite existente presupone
  SQLite en memoria y no debe redirigirse sin revisar sus supuestos.
- **E. Rendimiento:** cargar volumen de prueba representativo y usar
  `EXPLAIN ANALYZE` en reservas, economía, Dashboard, reportes y tendencias;
  documentar cardinalidad, plan, tiempo, memoria y consultas. No extrapolar
  cifras de una base vacía a producción.

## Comandos previstos, no ejecutados

Ejecutar solo tras autorización E2.2 y desde este directorio. El marcador
`<ruta-temporal-externa>` representa un archivo fuera del repositorio; no
sustituirlo por `.env`. Antes de `up`, inspeccionar nombres con `config` sin
imprimir secretos en el informe (la salida completa de `config` puede
contenerlos).

```powershell
$env:COMPOSE_DISABLE_ENV_FILE = '1'
$archivo = 'docs/laboratorio-percona/compose.yaml'
$credenciales = '<ruta-temporal-externa>'
docker compose --project-name sigo-e22a-percona84 --env-file $credenciales -f $archivo --profile e22a-lab up -d
# Consultas PDO de identidad y privilegios, luego migraciones con arnés aislado.
# Solo después de identificar contenedor, red y volumen exclusivos:
docker compose --project-name sigo-e22a-percona84 --env-file $credenciales -f $archivo --profile e22a-lab down --volumes
```

`down --volumes` elimina **solo** los recursos del proyecto Compose indicado;
antes debe verificarse que nombres y etiquetas coincidan exactamente con esta
configuración y que ningún recurso ajeno use ese proyecto. No ejecutar comandos
de borrado construidos desde listados de otros proyectos. Tras la limpieza,
verificar que no queda el contenedor/volumen/red E2.2, eliminar únicamente el
archivo temporal de credenciales por ruta literal comprobada y repetir hash e
inventario persistentes. No guardar secretos en Git.

## Riesgos que el laboratorio debe resolver

El DDL MySQL puede confirmar parcialmente una migración; colación y zona de
sesión pueden cambiar unicidad y fechas; los `CHECK` y triggers MySQL no han
sido ejecutados en SQLite; las consultas con bloqueos pueden sufrir esperas o
deadlocks. Los tests de concurrencia y rendimiento necesitan conexiones
realmente simultáneas y datos suficientes. RF-086 sigue sin cierre financiero
definitivo autorizado. Ninguna de estas condiciones queda certificada por
preparar este archivo.
