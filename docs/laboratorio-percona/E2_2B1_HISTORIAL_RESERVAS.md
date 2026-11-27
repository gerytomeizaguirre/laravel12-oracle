# E2.2B.1 — Protección del historial de reservas en Percona

Estado: **aplicada y validada solo en el laboratorio Percona** (`sigo_e22a_cert`: 51 migraciones, 31 triggers,
batería de integridad 80/80) y endurecida en E2.2B.2 (§6). No se ha aplicado en ninguna otra base.

## 1. Diagnóstico

| Punto | Resultado |
|---|---|
| Prueba | `[Hueco] borrar movimiento de reserva en MySQL` (E2.2B, 79 conformes / 1 no conforme) |
| Operación | `DELETE FROM movimientos_reserva WHERE id = ?` (también el borrado masivo y por reserva) |
| Tipo | Solo **DELETE**. INSERT ya está cubierto; UPDATE se comporta igual en ambos motores (ver §4) |
| Estado inicial | Reserva en uso con una entrega (6) y una devolución parcial (2) válidas |
| Esperado | Rechazo: «el historial de movimientos no se elimina» |
| Observado en Percona | `DELETE` aceptado (1 fila; 2 filas por reserva). Revertido con SAVEPOINT/ROLLBACK |
| Observado en SQLite | Rechazado por el trigger `movimientos_m93_sin_borrado` |
| Causa raíz | `2027_07_03_000001_movimientos_reservas_m93` crea ese trigger **solo en la rama SQLite**; la rama MySQL no tiene equivalente |
| Restricciones existentes en MySQL | `movimientos_m93_check` (CHECK de tipo, cantidad, pendiente, entrega/devolución), FK compuesta `(reserva_id, recurso_id, operacion_id)` → reserva (RESTRICT), FK a recurso, orden y usuarios, UNIQUE de `codigo`, `token_envio` y `reserva_entregada_id` |
| Regla de negocio | Documentada en M9.3 y en `App\Models\MovimientoReserva`: «la aplicación no edita ni elimina movimientos» |
| Prueba existente que lo exige | `EntregaDevolucionM93Test::test_la_base_rechaza_devoluciones_imposibles_y_el_borrado_de_movimientos` (pasa en SQLite; fallaría en Percona) |

**¿Basta una restricción declarativa?** No. CHECK, UNIQUE y FK validan las filas que se escriben o el borrado de un
**padre** referenciado; ninguna impide borrar la propia fila de `movimientos_reserva` (no tiene hijos que la
referencien). Retirar el privilegio `DELETE` sobre la tabla al usuario de la aplicación es una defensa complementaria
de operación (§5.5), pero depende de cada instalación y no viaja con las migraciones. Por eso se necesita un trigger
`BEFORE DELETE`, como los demás historiales protegidos de M10.

**Actions de M9 relacionadas** (`App\Actions\Recursos\CambiarEstadoReserva`): `activar` (entrega), `devolver`,
`liberar` (flujo heredado) y `cancelar`. Ninguna borra movimientos. `movimiento()` hace un INSERT y, a continuación, un
**UPDATE** que asigna `codigo = MOV-AAAA-NNNNN`. La idempotencia se apoya en el UNIQUE de `token_envio`.

**Riesgo actual:** con SQL directo (consola, script de mantenimiento, credencial comprometida) se pueden borrar entregas
y devoluciones. La reserva conservaría `cantidad_devuelta` y su estado, pero perdería quién recibió o devolvió, cuándo y
cuánto, y los informes, tendencias y bitácora apuntarían a movimientos inexistentes.

## 2. SQL de reproducción (Percona, revertido)

```sql
START TRANSACTION;
-- usuario, área, orden en ejecución, recurso por cantidad y reserva en uso (6, devueltas 2)
INSERT INTO movimientos_reserva (...) VALUES (..., 'entrega', 6, 6, ...);
INSERT INTO movimientos_reserva (...) VALUES (..., 'devolucion', 2, 4, ...);
DELETE FROM movimientos_reserva WHERE id = @devolucion;   -- Percona: 1 fila. SQLite: rechazado
ROLLBACK;
```

Script completo: `verificar_e22b1.php antes|despues` en el directorio temporal del laboratorio (fuera del repositorio).

## 3. Migración propuesta

`database/migrations/2027_10_15_000002_proteger_borrado_movimientos_reserva_mysql.php`

```sql
CREATE TRIGGER movimientos_m93_sin_borrado BEFORE DELETE ON movimientos_reserva FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'el historial de movimientos no se elimina'; END
```

- Solo `mysql`/`mariadb`. En SQLite no hace nada; su `down()` tampoco toca el trigger de M9.3.
- Mismo nombre y mensaje que en SQLite: un único nombre de regla en ambos motores.
- Si la migración está pendiente y ya existe un trigger con ese nombre, se detiene sin tocarlo, aunque parezca equivalente (E2.2B.2, §6).
- `down()` en MySQL: se niega si hay movimientos; sin historial, `DROP TRIGGER IF EXISTS` (E2.2B.2, §6).
- Aditiva: no edita migraciones históricas, no reconstruye tablas y no modifica registros.
- **Orden:** la última migración existente es `2027_10_15_000001_crear_notificaciones_m112`. El sufijo `000002` del mismo día garantiza que la nueva se ejecute después en una instalación nueva. Una migración generada con la fecha real actual (`2026_11_27_HHMMSS`) se habría ordenado **antes** de 31 migraciones existentes (de `2026_11_28` a `2027_10_15`). Las siguientes migraciones deben conservar un prefijo posterior.
- Necesita poder crear triggers con binlog activo (§5.5), igual que las 14 migraciones con triggers.

## 4. Decisión pendiente aparte: UPDATE

Hoy, en **ambos** motores, un `UPDATE` directo puede alterar un movimiento (SQLite solo valida el CHECK en UPDATE). Bloquearlo
cambiaría también las reglas de SQLite, por lo que **no se incluye**. Si se aprueba, una regla compatible con M9 debe
permitir únicamente asignar `codigo` de `NULL` a un valor una vez (y `updated_at`) y rechazar cualquier otro cambio:

```sql
-- MySQL (propuesta, no aplicada)
CREATE TRIGGER movimientos_reserva_sin_edicion BEFORE UPDATE ON movimientos_reserva FOR EACH ROW
BEGIN
  IF NOT (OLD.codigo IS NULL AND NEW.codigo IS NOT NULL)
       AND NOT (NEW.codigo <=> OLD.codigo) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'el historial de movimientos no se edita';
  END IF;
  IF NOT (NEW.reserva_id <=> OLD.reserva_id AND NEW.recurso_id <=> OLD.recurso_id AND NEW.operacion_id <=> OLD.operacion_id
      AND NEW.tipo <=> OLD.tipo AND NEW.cantidad <=> OLD.cantidad AND NEW.pendiente_despues <=> OLD.pendiente_despues
      AND NEW.actor_id <=> OLD.actor_id AND NEW.responsable_id <=> OLD.responsable_id AND NEW.ocurrido_at <=> OLD.ocurrido_at
      AND NEW.observaciones <=> OLD.observaciones AND NEW.token_envio <=> OLD.token_envio AND NEW.huella_envio <=> OLD.huella_envio
      AND NEW.reserva_entregada_id <=> OLD.reserva_entregada_id AND NEW.created_at <=> OLD.created_at) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'el historial de movimientos no se edita';
  END IF;
END
```

## 5. Revisión de compatibilidad (sin cambios aplicados)

### 5.1 TIMESTAMP y el año 2038
Hay 41 columnas TIMESTAMP además de `created_at`/`updated_at`. Todas guardan instantes del servidor (`now()`), salvo
tres que vienen del usuario y no admiten fechas futuras: `ordenes_correctivas.fecha_reporte`
(«no puede estar en el futuro»), `intervenciones_mantenimiento.fin_real` («no puede estar en el futuro») e `inicio_real`
(≤ fin real); `revisiones_intervencion` guarda una copia del mismo contenido validado en cada corrección. Las fechas planificadas futuras usan DATE (fechas límite,
comprometidas, programadas) y las reservas usan DATETIME (`inicio`, `fin`, hasta 2099 verificado). **Hoy ninguna
TIMESTAMP puede recibir una fecha posterior a 2038-01-19 03:14:07 UTC**. El límite sí afectará a todos los instantes del
sistema a partir de esa fecha: conviene planificar una migración a DATETIME en UTC antes de 2037.

### 5.2 UTC en la sesión MySQL de Laravel
`config/app.php` usa `timezone = UTC`, pero la conexión MySQL no fija `time_zone`: hereda `SYSTEM` del servidor. En el
laboratorio es UTC por coincidencia; en un servidor con otra zona, `TIMESTAMP` se convertiría al leer y escribir, y
`NOW()`/`CURRENT_TIMESTAMP` (valor por defecto de `eventos_auditoria.created_at`) quedaría desplazado.
E2.2B demostró el efecto: escrito 12:00 con sesión `+00:00`, leído 06:00 con `-06:00`. Propuesta (no aplicada), en
`config/database.php`, conexión `mysql` (Laravel ejecuta `SET time_zone` al conectar):

```php
'timezone' => '+00:00',
```

Usar el desplazamiento numérico: no depende de que las tablas de zonas horarias estén cargadas en el servidor.

### 5.3 Redondeo monetario involuntario
MySQL redondea `10.005` a `10.01` con solo una nota 1265, incluso en modo estricto. SIGO lo evita antes de llegar a la base:
`Dinero::monto` (`^\d{1,13}(\.\d{1,2})?$`, > 0, ≤ 9 999 999 999 999,99), `Dinero::cantidad` (`^\d{1,9}(\.\d{1,3})?$`) y
`Dinero::precio` (`^\d{1,11}(\.\d{1,4})?$`) rechazan cualquier decimal extra, signos, comas y exponentes. Los Form
Requests reciben los importes como `string` (`max:20`), las Actions los validan con esas funciones e `importe = cantidad × precio`
se redondea explícitamente con HALF_UP en el servidor. Las escalas coinciden con las columnas DECIMAL (15,2 / 12,3 / 15,4).
Pendiente para E2.2C: recorrer en Percona cada ruta que escribe importes y confirmar que ninguna escribe valores sin pasar por `Dinero`.

### 5.4 Colación `utf8mb4_unicode_ci`
Compara sin distinguir mayúsculas ni tildes y con PAD SPACE (ignora espacios finales). SQLite compara por bytes.
- **Correos** (`users.email`): `User` los pasa a minúsculas y quita espacios al guardar; inicio de sesión, recuperación, perfil y alta de usuarios también. Sin diferencia práctica.
- **Códigos validados** (áreas, recursos, activos, procesos, catálogo, categorías, monedas): se pasan a mayúsculas y los patrones solo admiten `A-Z`, `0-9` y guiones. Sin diferencia.
- **Códigos generados** (`OT-`, `MOV-`, `TCK-`…) y claves técnicas (`token_envio`, `ruta`, `clave`): ASCII o UUID. Sin diferencia.
- **Con diferencia**: claves normalizadas de texto libre, que solo pasan a minúsculas y colapsan espacios (`GestionProveedores::clave`): `proveedores.razon_clave`, `hitos_proyecto.nombre_vigente`, `entregables_proyecto.nombre_vigente`. «Panadería» y «Panaderia» son distintas en SQLite y **duplicadas en Percona**. Probablemente es el comportamiento deseado, pero un alta que pasa en SQLite podría fallar en Percona. Decidir la regla y probarla en E2.2C.

### 5.5 Triggers en producción sin privilegios administrativos permanentes
Con binlog activo, `CREATE TRIGGER` exige SUPER salvo con `log_bin_trust_function_creators = ON` (error 1419 en E2.2B).
Estrategia propuesta, pendiente de validar en E2.2C:
1. El DBA activa `log_bin_trust_function_creators` de forma persistente (`SET PERSIST` o configuración del servidor), una sola vez. Las demás cuentas no reciben SUPER.
2. **Cuenta de migración** (`DEFINER` de los triggers): DDL y `TRIGGER` solo sobre la base de SIGO. Se usa en los despliegues y se bloquea (`ACCOUNT LOCK`) el resto del tiempo; no debe eliminarse mientras existan triggers suyos. Verificar en E2.2C que los triggers siguen funcionando con la cuenta bloqueada.
3. **Cuenta de ejecución** (la que usa Laravel): solo `SELECT, INSERT, UPDATE` y el `DELETE` imprescindible, sin `TRIGGER`, `ALTER`, `DROP` ni `CREATE`. Opcional: sin `DELETE` sobre las tablas de historial (defensa en profundidad).
4. Alternativa si el DBA no acepta (1): aplicar los triggers con una cuenta administrativa en una ventana controlada y registrar la operación.

## 6. Aplicación (E2.2B.1) y endurecimiento (E2.2B.2)

**Aplicación en el laboratorio.** `artisan migrate` (arnés aislado, sin `migrate:fresh`): lote 2, `DONE`. Resultado: 51
migraciones, 31 triggers, sin otros cambios de tablas, columnas, índices, FK ni CHECK. Las Actions reales de M9
(entrega, devoluciones parcial y total, códigos, idempotencia y rollback) siguen funcionando; cinco formas de DELETE se
rechazan con `45000 / 1644`; la batería de integridad de E2.2B pasa a 80/80.

**Endurecimiento.**
- `up()`: si la migración está pendiente y ya existe `movimientos_m93_sin_borrado`, lanza una excepción y no crea,
  reemplaza ni borra nada. No se acepta un trigger por coincidir nombre, momento, evento o tabla: su origen y su regla
  efectiva no constan en la historia de migraciones. El DBA debe revisarlo (`SHOW CREATE TRIGGER`) antes de migrar.
- `down()`: en MySQL se niega mientras haya movimientos; sin historial retira solo su trigger. En SQLite no actúa.
- La creación cuando el trigger no existe es la misma sentencia.

**Pruebas.**
- PHPUnit, SQLite y una conexión MySQL simulada estricta. Cubren la creación, el trigger previo distinto (otro momento
  u otro evento), el previo equivalente sin migración registrada, la ausencia de escrituras al fallar, la reversión con y
  sin historial y SQLite sin cambios. Se comprobó que la lógica anterior hace fallar tres de esas pruebas.
- Percona real: `up()` sobre `sigo_e22a_cert` se detiene sin modificar el trigger instalado. Se usó además un esquema
  desechable con los mismos escenarios, eliminado al terminar. La huella de `sigo_e22a_cert` quedó idéntica.

**Riesgo residual: `TRUNCATE`.** MySQL no activa triggers DELETE con `TRUNCATE TABLE`, y ninguna FK apunta a
`movimientos_reserva` que lo impida (comprobado en el esquema desechable: aceptado). Requiere el privilegio `DROP`. La
mitigación es la cuenta de ejecución sin `DROP` (§5.5); el laboratorio la tiene porque su usuario recibe `ALL` sobre la base.
