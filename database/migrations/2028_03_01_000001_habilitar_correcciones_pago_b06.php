<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * B-06 (D-01 a D-07 del diseño de B-06–B-08): corrección de pagos registrados mediante actos nuevos, sin pagos
 * negativos ni movimientos bancarios.
 * - Anulación acreditada (D-01, D-02): `solicitudes_anulacion_pago` (solicitada → autorizada | retirada). El pago pasa de
 *   «registrado» a «anulado» (única transición desde registrado), conserva todo su contenido y solo admite la anulación
 *   que respalda una solicitud autorizada por quien figura como anulador. Quien autoriza no es quien solicitó, quien
 *   registró el pago ni quien autorizó su solicitud de pago original.
 * - Pago sustituto (D-03): `pagos.corrige_pago_id` enlaza un pago nuevo con uno anulado del mismo gasto; un único
 *   sustituto vigente (los borradores cancelados no cuentan).
 * - Reintegro (D-05): `reintegros_pago` (solicitado → autorizado | retirado), con fecha del ingreso y evidencia. Lo
 *   autorizado de un pago nunca supera su importe; reduce el pagado neto y no toca gasto, compromiso ni disponibilidad.
 * - Evidencia: `evidencias_correccion_economica`, un documento privado por acto (anulación, reintegro o solicitud de
 *   cierre de compromiso de B-07), inmutable y sin borrado.
 * - Saldos: pagado neto = Σ pagos registrados − Σ reintegros autorizados de esos pagos. El saldo del gasto y la
 *   anulación de un gasto (D-07: solo con pagado neto cero) se recalculan sobre ese neto.
 * Ampliación compatible: tablas y columnas nuevas; no modifica filas existentes. Sustituye triggers/CHECK de M10.4.
 * En SQLite las columnas nuevas de `pagos` no declaran clave foránea (añadirla reconstruiría la tabla y sus triggers):
 * la referencia se valida por trigger; en MySQL/Percona se declaran las claves foráneas.
 */
return new class extends Migration
{
    private const TRIGGERS_PAGO = ['pagos_m104_insert', 'pagos_m104_update', 'movimientos_pago_m104_insert', 'movimientos_pago_m104_update',
        'pagos_m104_historia', 'pagos_m104_saldo', 'gastos_m104_con_pagos'];

    private const TRIGGERS_NUEVOS = ['pagos_b06_anulacion', 'pagos_b06_sustituto_insert', 'pagos_b06_sustituto_update',
        'solicitudes_anulacion_pago_estado_insert', 'solicitudes_anulacion_pago_estado_update', 'solicitudes_anulacion_pago_alta',
        'solicitudes_anulacion_pago_historia', 'solicitudes_anulacion_pago_independencia', 'solicitudes_anulacion_pago_no_delete',
        'reintegros_pago_estado_insert', 'reintegros_pago_estado_update', 'reintegros_pago_alta', 'reintegros_pago_historia',
        'reintegros_pago_saldo', 'reintegros_pago_independencia', 'reintegros_pago_no_delete',
        'evidencias_correccion_estado_insert', 'evidencias_correccion_no_update', 'evidencias_correccion_no_delete'];

    public function up(): void
    {
        $mysql = $this->mysql();
        Schema::table('pagos', function (Blueprint $table) use ($mysql) {
            $table->unsignedBigInteger('corrige_pago_id')->nullable()->after('gasto_id');
            $table->unsignedBigInteger('anulado_por_id')->nullable()->after('motivo_cancelacion');
            $table->timestamp('anulado_at')->nullable()->after('anulado_por_id');
            $table->index('corrige_pago_id');
            if ($mysql) {
                $table->foreign('corrige_pago_id')->references('id')->on('pagos')->restrictOnDelete();
                $table->foreign('anulado_por_id')->references('id')->on('users')->restrictOnDelete();
            }
        });
        Schema::create('solicitudes_anulacion_pago', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pago_id')->constrained('pagos')->restrictOnDelete();
            $table->foreignId('abierta_pago_id')->nullable()->unique()->constrained('pagos')->restrictOnDelete();
            $table->text('motivo');
            $table->char('huella', 64);
            $table->string('estado', 20);
            $table->foreignId('solicitado_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('solicitado_at');
            $table->uuid('token_envio')->unique();
            $table->foreignId('autorizado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('autorizado_at')->nullable();
            $table->uuid('token_decision')->nullable()->unique();
            $table->foreignId('retirado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('retirado_at')->nullable();
            $table->uuid('token_retiro')->nullable()->unique();
            $table->timestamps();
            $table->index(['pago_id', 'id'], 'sol_anul_pago_historial');
        });
        Schema::create('reintegros_pago', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pago_id')->constrained('pagos')->restrictOnDelete();
            $table->foreignId('abierto_pago_id')->nullable()->unique()->constrained('pagos')->restrictOnDelete();
            $table->decimal('importe', 15, 2);
            $table->date('fecha_ingreso');
            $table->string('referencia_ingreso', 60)->nullable();
            $table->text('motivo');
            $table->char('huella', 64);
            $table->string('estado', 20);
            $table->foreignId('solicitado_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('solicitado_at');
            $table->uuid('token_envio')->unique();
            $table->foreignId('autorizado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('autorizado_at')->nullable();
            $table->uuid('token_decision')->nullable()->unique();
            $table->foreignId('retirado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('retirado_at')->nullable();
            $table->uuid('token_retiro')->nullable()->unique();
            $table->timestamps();
            $table->index(['pago_id', 'estado']);
        });
        Schema::create('evidencias_correccion_economica', function (Blueprint $table) {
            $table->id();
            // Nombres explícitos: los automáticos superan los 64 caracteres de MySQL/Percona.
            $table->foreignId('solicitud_anulacion_pago_id')->nullable()->unique('evid_corr_econ_sol_anul_pago_unique')
                ->constrained('solicitudes_anulacion_pago', 'id', 'evid_corr_econ_sol_anul_pago_foreign')->restrictOnDelete();
            $table->foreignId('reintegro_pago_id')->nullable()->unique()->constrained('reintegros_pago')->restrictOnDelete();
            $table->foreignId('solicitud_cierre_compromiso_id')->nullable()->unique('evid_corr_econ_sol_cierre_comp_unique')
                ->constrained('solicitudes_cierre_compromiso', 'id', 'evid_corr_econ_sol_cierre_comp_foreign')->restrictOnDelete();
            $table->string('nombre_original', 255);
            $table->string('ruta', 255)->unique();
            $table->string('mime', 100);
            $table->unsignedBigInteger('tamano');
            $table->char('sha256', 64);
            $table->foreignId('registrado_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->index('sha256');
        });
        $this->restriccionesPago(true);
        $this->restriccionesNuevas();
    }

    /** Reversión con conservación: se niega si existe cualquier anulación, sustituto, reintegro o evidencia. */
    public function down(): void
    {
        foreach (['solicitudes_anulacion_pago', 'reintegros_pago', 'evidencias_correccion_economica'] as $tabla) {
            if (Schema::hasTable($tabla) && DB::table($tabla)->exists()) {
                throw new RuntimeException('La reversión eliminaría anulaciones, reintegros o evidencias de pagos. Usa una migración correctiva hacia delante.');
            }
        }
        if (DB::table('pagos')->where(fn ($q) => $q->where('estado', 'anulado')->orWhereNotNull('corrige_pago_id')->orWhereNotNull('anulado_por_id'))->exists()) {
            throw new RuntimeException('Hay pagos anulados o sustitutos: no se revierte B-06.');
        }
        foreach (self::TRIGGERS_NUEVOS as $trigger) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
        }
        Schema::dropIfExists('evidencias_correccion_economica');
        Schema::dropIfExists('reintegros_pago');
        Schema::dropIfExists('solicitudes_anulacion_pago');
        // Las reglas ampliadas nombran las columnas nuevas: se retiran antes de eliminarlas y se recrean las de M10.4.
        foreach (self::TRIGGERS_PAGO as $trigger) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
        }
        $mysql = $this->mysql();
        if ($mysql) {
            DB::statement('ALTER TABLE pagos DROP CHECK pagos_m104_check');
            DB::statement('ALTER TABLE movimientos_pago DROP CHECK movimientos_pago_m104_check');
        }
        Schema::table('pagos', function (Blueprint $table) use ($mysql) {
            if ($mysql) {
                $table->dropForeign(['corrige_pago_id']);
                $table->dropForeign(['anulado_por_id']);
            }
            $table->dropIndex(['corrige_pago_id']);
            $table->dropColumn(['corrige_pago_id', 'anulado_por_id', 'anulado_at']);
        });
        $this->restriccionesPago(false, false);
    }

    private function mysql(): bool
    {
        $driver = DB::connection($this->getConnection())->getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb', 'sqlite'], true)) {
            throw new RuntimeException('Motor no soportado para las correcciones de pago.');
        }

        return $driver !== 'sqlite';
    }

    private function exacto(string $expr): string
    {
        return $this->mysql() ? "CAST({$expr} AS BINARY)" : $expr;
    }

    private function centavos(string $expr): string
    {
        return $this->mysql() ? "ROUND({$expr} * 100)" : "CAST(ROUND({$expr} * 100) AS INTEGER)";
    }

    /** Comparación segura ante NULL; los textos, exactos en MySQL. */
    private function distinto(string $campo, bool $texto = false): string
    {
        [$nuevo, $viejo] = $texto ? [$this->exacto("NEW.{$campo}"), $this->exacto("OLD.{$campo}")] : ["NEW.{$campo}", "OLD.{$campo}"];

        return $this->mysql() ? "NOT ({$nuevo} <=> {$viejo})" : "{$nuevo} IS NOT {$viejo}";
    }

    private function crear(string $nombre, string $momento, string $condicion, string $mensaje): void
    {
        DB::unprepared("DROP TRIGGER IF EXISTS {$nombre}");
        if ($this->mysql()) {
            DB::unprepared("CREATE TRIGGER {$nombre} {$momento} FOR EACH ROW BEGIN IF {$condicion} THEN "
                ."SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$mensaje}'; END IF; END");
        } else {
            DB::unprepared("CREATE TRIGGER {$nombre} {$momento} WHEN {$condicion} BEGIN SELECT RAISE(ABORT, '{$mensaje}'); END");
        }
    }

    /** CHECK en MySQL; en SQLite, triggers de alta y actualización con la misma regla. */
    private function check(string $tabla, string $nombre, string $regla, string $mensaje, bool $reemplazar): void
    {
        if ($this->mysql()) {
            if ($reemplazar) {
                DB::statement("ALTER TABLE {$tabla} DROP CHECK {$nombre}_check");
            }
            DB::statement("ALTER TABLE {$tabla} ADD CONSTRAINT {$nombre}_check CHECK (".str_replace('NEW.', '', $regla).')');

            return;
        }
        foreach (['INSERT', 'UPDATE'] as $evento) {
            $trigger = "{$nombre}_".strtolower($evento);
            DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
            DB::unprepared("CREATE TRIGGER {$trigger} BEFORE {$evento} ON {$tabla} WHEN NOT ({$regla}) BEGIN SELECT RAISE(ABORT, '{$mensaje}'); END");
        }
    }

    /** Reglas de pagos: con $b06, la versión ampliada; sin él, la original de M10.4 (para la reversión). */
    private function restriccionesPago(bool $b06, bool $reemplazarCheck = true): void
    {
        $estado = $this->exacto('NEW.estado');
        $estados = $b06 ? "'borrador','registrado','cancelado','anulado'" : "'borrador','registrado','cancelado'";
        $pago = "NEW.importe > 0 AND NEW.version >= 1 AND {$estado} IN ({$estados})"
            ." AND {$this->exacto('NEW.metodo')} IN ('transferencia','cheque','efectivo','otro')";
        if ($b06) {
            $pago .= " AND (({$estado} = 'anulado' AND NEW.anulado_por_id IS NOT NULL AND NEW.anulado_at IS NOT NULL)"
                ." OR ({$estado} <> 'anulado' AND NEW.anulado_por_id IS NULL AND NEW.anulado_at IS NULL))";
        }
        // El nombre del CHECK/trigger es el de M10.4 (`pagos_m104`): la reversión de M10.4 sigue retirándolos.
        $this->check('pagos', 'pagos_m104', $pago, 'pago inconsistente', $reemplazarCheck);
        $tipos = $b06 ? "'registro','cancelacion','anulacion'" : "'registro','cancelacion'";
        $this->check('movimientos_pago', 'movimientos_pago_m104', "{$this->exacto('NEW.tipo')} IN ({$tipos})", 'pago inconsistente', $reemplazarCheck);

        [$viejo, $nuevo] = [$this->exacto('OLD.estado'), $this->exacto('NEW.estado')];
        $identidad = ' OR NEW.operacion_id <> OLD.operacion_id OR NEW.presupuesto_id <> OLD.presupuesto_id OR NEW.gasto_id <> OLD.gasto_id'
            ." OR {$this->exacto('NEW.token_envio')} <> {$this->exacto('OLD.token_envio')} OR NEW.creado_por_id <> OLD.creado_por_id";
        if ($b06) {
            // Desde registrado solo se pasa a anulado y sin cambiar ningún dato del desembolso (P1).
            $contenido = ['codigo' => true, 'compromiso_presupuestario_id' => false, 'contrato_id' => false, 'proveedor_id' => false,
                'moneda_id' => false, 'importe' => false, 'fecha_pago' => false, 'metodo' => true, 'referencia' => true,
                'huella_referencia' => true, 'observacion' => true, 'version' => false, 'huella_envio' => true,
                'token_ultima_edicion' => true, 'huella_ultima_edicion' => true, 'editado_por_id' => false,
                'registrado_por_id' => false, 'registrado_at' => false, 'cancelado_por_id' => false, 'cancelado_at' => false,
                'motivo_cancelacion' => true, 'created_at' => false];
            $cambios = implode(' OR ', array_map(fn (string $campo, bool $texto) => $this->distinto($campo, $texto), array_keys($contenido), $contenido));
            $historia = "({$viejo} = 'borrador' AND {$nuevo} NOT IN ('borrador','registrado','cancelado'))"
                ." OR ({$viejo} = 'registrado' AND ({$nuevo} <> 'anulado' OR {$cambios}))"
                ." OR {$viejo} IN ('cancelado','anulado')"
                ." OR ({$viejo} <> 'registrado' AND (NEW.anulado_por_id IS NOT NULL OR NEW.anulado_at IS NOT NULL))"
                .$identidad.' OR '.$this->distinto('corrige_pago_id');
        } else {
            $historia = "{$viejo} <> 'borrador' OR {$nuevo} NOT IN ('borrador','registrado','cancelado')".$identidad;
        }
        $this->crear('pagos_m104_historia', 'BEFORE UPDATE ON pagos', $historia, 'pago registrado inmutable');

        // Saldo: Σ neto de los demás pagos registrados del gasto + este importe ≤ gasto (centavos enteros).
        $c = fn (string $expr) => $this->centavos($expr);
        $registrados = 'COALESCE((SELECT SUM('.$c('p.importe').") FROM pagos p WHERE p.gasto_id = NEW.gasto_id AND p.estado = 'registrado' AND p.id <> NEW.id), 0)";
        if ($b06) {
            $registrados = "({$registrados} - COALESCE((SELECT SUM(".$c('r.importe').') FROM reintegros_pago r JOIN pagos p ON p.id = r.pago_id'
                ." WHERE p.gasto_id = NEW.gasto_id AND p.estado = 'registrado' AND p.id <> NEW.id AND r.estado = 'autorizado'), 0))";
        }
        $this->crear('pagos_m104_saldo', 'BEFORE UPDATE ON pagos', "NEW.estado = 'registrado' AND OLD.estado <> 'registrado' AND "
            .$registrados.' + '.$c('NEW.importe').' > (SELECT '.$c('g.importe').' FROM gastos g WHERE g.id = NEW.gasto_id)', 'pago excede el saldo del gasto');

        // D-07: un gasto confirmado deja de estarlo solo con pagado neto cero en cada pago registrado.
        $conPagos = $b06
            ? "EXISTS (SELECT 1 FROM pagos p WHERE p.gasto_id = NEW.id AND p.estado = 'registrado' AND ".$c('p.importe')
                .' > COALESCE((SELECT SUM('.$c('r.importe').") FROM reintegros_pago r WHERE r.pago_id = p.id AND r.estado = 'autorizado'), 0))"
            : "EXISTS (SELECT 1 FROM pagos p WHERE p.gasto_id = NEW.id AND p.estado = 'registrado')";
        $this->crear('gastos_m104_con_pagos', 'BEFORE UPDATE ON gastos', "NEW.estado <> OLD.estado AND OLD.estado = 'confirmado' AND ".$conPagos,
            'gasto con pagos registrados');
    }

    private function restriccionesNuevas(): void
    {
        $e = fn (string $expr) => $this->exacto($expr);
        $c = fn (string $expr) => $this->centavos($expr);

        // Anulación: solo con su solicitud autorizada por el mismo anulador y sin reintegros autorizados del pago.
        $this->crear('pagos_b06_anulacion', 'BEFORE UPDATE ON pagos', "{$e('NEW.estado')} = 'anulado' AND {$e('OLD.estado')} = 'registrado' AND ("
            ."NOT EXISTS (SELECT 1 FROM solicitudes_anulacion_pago s WHERE s.pago_id = NEW.id AND s.estado = 'autorizada'"
            .' AND s.autorizado_por_id = NEW.anulado_por_id)'
            ." OR EXISTS (SELECT 1 FROM reintegros_pago r WHERE r.pago_id = NEW.id AND r.estado IN ('solicitado','autorizado')))",
            'anulacion de pago sin autorizacion');
        // Sustituto: corrige un pago anulado del mismo gasto y es el único vigente (los borradores cancelados no cuentan).
        $sustituto = "NEW.corrige_pago_id IS NOT NULL AND {$e('NEW.estado')} <> 'cancelado' AND ("
            ."NOT EXISTS (SELECT 1 FROM pagos o WHERE o.id = NEW.corrige_pago_id AND o.estado = 'anulado' AND o.gasto_id = NEW.gasto_id)"
            ." OR EXISTS (SELECT 1 FROM pagos s WHERE s.corrige_pago_id = NEW.corrige_pago_id AND (NEW.id IS NULL OR s.id <> NEW.id) AND s.estado <> 'cancelado'))";
        $this->crear('pagos_b06_sustituto_insert', 'BEFORE INSERT ON pagos', $sustituto, 'pago sustituto inconsistente');
        $this->crear('pagos_b06_sustituto_update', 'BEFORE UPDATE ON pagos', $sustituto, 'pago sustituto inconsistente');

        foreach (['solicitudes_anulacion_pago' => ['solicitada', 'autorizada', 'retirada', 'abierta_pago_id'],
            'reintegros_pago' => ['solicitado', 'autorizado', 'retirado', 'abierto_pago_id']] as $tabla => [$abierto, $autorizado, $retirado, $marca]) {
            $estado = $e('NEW.estado');
            $sinDecision = 'NEW.autorizado_por_id IS NULL AND NEW.autorizado_at IS NULL AND NEW.token_decision IS NULL';
            $sinRetiro = 'NEW.retirado_por_id IS NULL AND NEW.retirado_at IS NULL AND NEW.token_retiro IS NULL';
            $check = "{$estado} IN ('{$abierto}','{$autorizado}','{$retirado}')"
                .($tabla === 'reintegros_pago' ? ' AND NEW.importe > 0' : '')
                ." AND (({$estado} = '{$abierto}' AND NEW.{$marca} = NEW.pago_id AND {$sinDecision} AND {$sinRetiro})"
                ." OR ({$estado} = '{$autorizado}' AND NEW.{$marca} IS NULL AND NEW.autorizado_por_id IS NOT NULL AND NEW.autorizado_at IS NOT NULL"
                ." AND NEW.token_decision IS NOT NULL AND NEW.autorizado_por_id <> NEW.solicitado_por_id AND {$sinRetiro})"
                ." OR ({$estado} = '{$retirado}' AND NEW.{$marca} IS NULL AND NEW.retirado_por_id IS NOT NULL AND NEW.retirado_at IS NOT NULL"
                ." AND NEW.token_retiro IS NOT NULL AND {$sinDecision}))";
            $this->check($tabla, "{$tabla}_estado", $check, 'correccion de pago inconsistente', false);
            // Nace abierta y sobre un pago registrado; un reintegro nace dentro del neto reintegrable (centavos enteros).
            $this->crear("{$tabla}_alta", "BEFORE INSERT ON {$tabla}", "{$estado} <> '{$abierto}'"
                ." OR (SELECT p.estado FROM pagos p WHERE p.id = NEW.pago_id) <> 'registrado'"
                .($tabla === 'reintegros_pago' ? ' OR COALESCE((SELECT SUM('.$c('r.importe').") FROM reintegros_pago r WHERE r.pago_id = NEW.pago_id AND r.estado = 'autorizado'), 0)"
                    .' + '.$c('NEW.importe').' > (SELECT '.$c('p.importe').' FROM pagos p WHERE p.id = NEW.pago_id)' : ''),
                'correccion de pago inconsistente');
            $contenido = "{$e('OLD.estado')} <> '{$abierto}' OR NEW.pago_id <> OLD.pago_id"
                ." OR {$e('NEW.motivo')} <> {$e('OLD.motivo')} OR {$e('NEW.huella')} <> {$e('OLD.huella')}"
                ." OR NEW.solicitado_por_id <> OLD.solicitado_por_id OR {$e('NEW.token_envio')} <> {$e('OLD.token_envio')}"
                .($tabla === 'reintegros_pago' ? " OR {$c('NEW.importe')} <> {$c('OLD.importe')} OR NEW.fecha_ingreso <> OLD.fecha_ingreso"
                    .' OR '.$this->distinto('referencia_ingreso', true) : '');
            $this->crear("{$tabla}_historia", "BEFORE UPDATE ON {$tabla}", $contenido, 'correccion de pago inmutable');
            $this->crear("{$tabla}_no_delete", "BEFORE DELETE ON {$tabla}", '1 = 1', 'historial economico protegido');
        }
        // Independencia también en la base: no autoriza quien registró el pago; en la anulación, tampoco quien autorizó
        // la solicitud de pago original (D-02).
        $this->crear('solicitudes_anulacion_pago_independencia', 'BEFORE UPDATE ON solicitudes_anulacion_pago', "{$e('NEW.estado')} = 'autorizada' AND ("
            .'NEW.autorizado_por_id = (SELECT p.registrado_por_id FROM pagos p WHERE p.id = NEW.pago_id)'
            .' OR EXISTS (SELECT 1 FROM solicitudes_pago sp WHERE sp.pago_id = NEW.pago_id AND sp.autorizado_por_id = NEW.autorizado_por_id))',
            'autorizacion no independiente');
        $this->crear('reintegros_pago_independencia', 'BEFORE UPDATE ON reintegros_pago', "{$e('NEW.estado')} = 'autorizado'"
            .' AND NEW.autorizado_por_id = (SELECT p.registrado_por_id FROM pagos p WHERE p.id = NEW.pago_id)', 'autorizacion no independiente');
        // Lo reintegrado de un pago registrado nunca supera su importe (centavos enteros).
        $this->crear('reintegros_pago_saldo', 'BEFORE UPDATE ON reintegros_pago', "{$e('NEW.estado')} = 'autorizado' AND {$e('OLD.estado')} <> 'autorizado' AND ("
            ."(SELECT p.estado FROM pagos p WHERE p.id = NEW.pago_id) <> 'registrado'"
            .' OR COALESCE((SELECT SUM('.$c('r.importe').") FROM reintegros_pago r WHERE r.pago_id = NEW.pago_id AND r.estado = 'autorizado' AND r.id <> NEW.id), 0)"
            .' + '.$c('NEW.importe').' > (SELECT '.$c('p.importe').' FROM pagos p WHERE p.id = NEW.pago_id))', 'reintegro excede el neto del pago');

        // Evidencia: exactamente un acto; inmutable y sin borrado.
        $uno = '((NEW.solicitud_anulacion_pago_id IS NOT NULL) + (NEW.reintegro_pago_id IS NOT NULL) + (NEW.solicitud_cierre_compromiso_id IS NOT NULL)) = 1'
            .' AND NEW.tamano > 0';
        if ($this->mysql()) {
            DB::statement('ALTER TABLE evidencias_correccion_economica ADD CONSTRAINT evidencias_correccion_check CHECK ('.str_replace('NEW.', '', $uno).')');
        } else {
            $this->crear('evidencias_correccion_estado_insert', 'BEFORE INSERT ON evidencias_correccion_economica', "NOT ({$uno})", 'evidencia inconsistente');
        }
        $this->crear('evidencias_correccion_no_update', 'BEFORE UPDATE ON evidencias_correccion_economica', '1 = 1', 'historial economico protegido');
        $this->crear('evidencias_correccion_no_delete', 'BEFORE DELETE ON evidencias_correccion_economica', '1 = 1', 'historial economico protegido');
    }
};
