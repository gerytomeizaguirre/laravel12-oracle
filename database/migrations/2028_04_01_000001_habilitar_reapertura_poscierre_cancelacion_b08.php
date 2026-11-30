<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * B-08 (D-20 a D-25): reapertura de cierres, ajustes posteriores al cierre y cierre de cancelación.
 *
 * P1 sin estado «reabierto»: el cierre confirmado no se modifica nunca (sus triggers de M10.5/B-08 ya lo impiden). Su
 * vigencia se deriva de un acto nuevo:
 * - `reaperturas_cierre_financiero` (solicitada → autorizada | denegada | retirada) enlaza el cierre original; una sola
 *   reapertura autorizada por cierre (`reabierto_cierre_id` único) y solo mientras la orden no sea terminal.
 * - `cierres_financieros.ciclo`: número de reaperturas autorizadas de la orden al solicitar el cierre. La unicidad
 *   (`cerrada_operacion_id`, `ciclo`) sustituye a la de `cerrada_operacion_id`: un cierre confirmado por ciclo, y el
 *   vigente es el del ciclo actual. Confirmar exige el ciclo actual; reabrir exige que el cierre sea el vigente.
 * - `cierres_financieros.tipo`: «ordinario» o «cancelacion» (D-24), coherente con el estado de la orden; el de
 *   cancelación nunca sirve para finalizar (la orden cancelada es terminal).
 *
 * Ajustes poscierre (D-22): `ajustes_poscierre` (solicitado → autorizado → aplicado | denegado | retirado) referencia el
 * cierre vigente de una orden terminal y habilita un único acto ya existente (anulación de pago, reintegro o anulación de
 * gasto), que conserva sus reglas y su autorización propia y se enlaza por `ajuste_poscierre_id`. El ajuste queda
 * «aplicado» solo cuando ese acto se autoriza. Quién autoriza el ajuste (D-23) está pendiente: la aplicación lo bloquea.
 *
 * Evidencia: `evidencias_correccion_economica` admite también la reapertura y el ajuste (exactamente un acto).
 *
 * Ampliación compatible: tablas y columnas nuevas; no modifica filas existentes (ciclo 0, tipo «ordinario»). En SQLite
 * las columnas añadidas a tablas existentes no declaran clave foránea (reconstruiría la tabla y sus triggers); en
 * MySQL/Percona sí. La reversión se niega si existe cualquier dato nuevo.
 */
return new class extends Migration
{
    private const SUBYACENTES = [
        'solicitudes_anulacion_pago' => ['acto' => 'anulacion_pago', 'objetivo' => 'pago_id', 'autorizado' => 'autorizada'],
        'reintegros_pago' => ['acto' => 'reintegro_pago', 'objetivo' => 'pago_id', 'autorizado' => 'autorizado'],
        'solicitudes_anulacion_gasto' => ['acto' => 'anulacion_gasto', 'objetivo' => 'gasto_id', 'autorizado' => 'autorizada'],
    ];

    public function up(): void
    {
        $mysql = $this->mysql();
        Schema::table('cierres_financieros', function (Blueprint $table) {
            $table->string('tipo', 20)->default('ordinario')->after('estado');
            $table->unsignedInteger('ciclo')->default(0)->after('tipo');
        });
        // Primero el índice compuesto (empieza por la misma columna: en MySQL sigue sirviendo a su clave foránea).
        Schema::table('cierres_financieros', fn (Blueprint $table) => $table->unique(['cerrada_operacion_id', 'ciclo'], 'cierres_financieros_vigencia_unique'));
        Schema::table('cierres_financieros', fn (Blueprint $table) => $table->dropUnique(['cerrada_operacion_id']));

        Schema::create('reaperturas_cierre_financiero', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 30)->nullable()->unique();
            $table->foreignId('operacion_id')->constrained('operaciones')->restrictOnDelete();
            $table->foreignId('cierre_financiero_id')->constrained('cierres_financieros')->restrictOnDelete();
            $table->foreignId('abierta_cierre_id')->nullable()->unique()->constrained('cierres_financieros')->restrictOnDelete();
            $table->foreignId('reabierto_cierre_id')->nullable()->unique()->constrained('cierres_financieros')->restrictOnDelete();
            $table->text('motivo');
            $table->char('huella', 64);
            $table->string('estado', 20);
            $table->foreignId('solicitado_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('solicitado_at');
            $table->uuid('token_envio')->unique();
            $table->foreignId('decidido_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decidido_at')->nullable();
            $table->text('motivo_decision')->nullable();
            $table->boolean('excluye_confirmador')->nullable();
            $table->uuid('token_decision')->nullable()->unique();
            $table->foreignId('retirado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('retirado_at')->nullable();
            $table->uuid('token_retiro')->nullable()->unique();
            $table->timestamps();
            $table->index(['operacion_id', 'id'], 'reaperturas_cierre_historial');
        });

        Schema::create('ajustes_poscierre', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 30)->nullable()->unique();
            $table->foreignId('operacion_id')->constrained('operaciones')->restrictOnDelete();
            $table->foreignId('cierre_financiero_id')->constrained('cierres_financieros')->restrictOnDelete();
            $table->string('acto', 30);
            $table->foreignId('pago_id')->nullable()->constrained('pagos')->restrictOnDelete();
            $table->foreignId('gasto_id')->nullable()->constrained('gastos')->restrictOnDelete();
            $table->string('abierto_clave', 60)->nullable()->unique();
            $table->text('motivo');
            $table->char('huella', 64);
            $table->string('estado', 20);
            $table->string('facultad_autorizacion', 20)->nullable();
            $table->foreignId('solicitado_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('solicitado_at');
            $table->uuid('token_envio')->unique();
            $table->foreignId('decidido_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decidido_at')->nullable();
            $table->text('motivo_decision')->nullable();
            $table->uuid('token_decision')->nullable()->unique();
            $table->foreignId('retirado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('retirado_at')->nullable();
            $table->uuid('token_retiro')->nullable()->unique();
            $table->timestamp('aplicado_at')->nullable();
            $table->timestamps();
            $table->index(['operacion_id', 'id'], 'ajustes_poscierre_historial');
        });

        foreach (array_keys(self::SUBYACENTES) as $tabla) {
            Schema::table($tabla, function (Blueprint $table) use ($mysql, $tabla) {
                $table->unsignedBigInteger('ajuste_poscierre_id')->nullable();
                $table->index('ajuste_poscierre_id', "{$tabla}_ajuste_idx");
                if ($mysql) {
                    $table->foreign('ajuste_poscierre_id', "{$tabla}_ajuste_fk")->references('id')->on('ajustes_poscierre')->restrictOnDelete();
                }
            });
        }
        Schema::table('evidencias_correccion_economica', function (Blueprint $table) use ($mysql) {
            $table->unsignedBigInteger('reapertura_cierre_financiero_id')->nullable()->unique('evidencias_correccion_reapertura_unique');
            $table->unsignedBigInteger('ajuste_poscierre_id')->nullable()->unique('evidencias_correccion_ajuste_unique');
            if ($mysql) {
                $table->foreign('reapertura_cierre_financiero_id', 'evidencias_correccion_reapertura_fk')->references('id')->on('reaperturas_cierre_financiero')->restrictOnDelete();
                $table->foreign('ajuste_poscierre_id', 'evidencias_correccion_ajuste_fk')->references('id')->on('ajustes_poscierre')->restrictOnDelete();
            }
        });

        $this->restriccionesCierre();
        $this->restriccionesReapertura();
        $this->restriccionesAjuste();
        $this->evidencia(true);
    }

    /** Reversión con conservación: se niega si existe cualquier reapertura, ajuste, cierre de cancelación o ciclo posterior. */
    public function down(): void
    {
        foreach (['reaperturas_cierre_financiero', 'ajustes_poscierre'] as $tabla) {
            if (Schema::hasTable($tabla) && DB::table($tabla)->exists()) {
                throw new RuntimeException('La reversión eliminaría reaperturas o ajustes posteriores al cierre. Usa una migración correctiva hacia delante.');
            }
        }
        if (DB::table('cierres_financieros')->where(fn ($q) => $q->where('tipo', '<>', 'ordinario')->orWhere('ciclo', '<>', 0))->exists()) {
            throw new RuntimeException('Hay cierres de cancelación o cierres posteriores a una reapertura: no se revierte.');
        }
        foreach (self::TRIGGERS as $trigger) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
        }
        $mysql = $this->mysql();
        if ($mysql) {
            foreach (['cierres_financieros_b08r', 'reaperturas_cierre_estado', 'ajustes_poscierre_estado'] as $check) {
                $tabla = str_starts_with($check, 'cierres') ? 'cierres_financieros' : (str_starts_with($check, 'reaperturas') ? 'reaperturas_cierre_financiero' : 'ajustes_poscierre');
                DB::statement("ALTER TABLE {$tabla} DROP CHECK {$check}_check");
            }
        }
        $this->evidencia(false);
        Schema::table('evidencias_correccion_economica', function (Blueprint $table) use ($mysql) {
            if ($mysql) {
                $table->dropForeign('evidencias_correccion_reapertura_fk');
                $table->dropForeign('evidencias_correccion_ajuste_fk');
            }
            $table->dropUnique('evidencias_correccion_reapertura_unique');
            $table->dropUnique('evidencias_correccion_ajuste_unique');
        });
        Schema::table('evidencias_correccion_economica', fn (Blueprint $table) => $table->dropColumn(['reapertura_cierre_financiero_id', 'ajuste_poscierre_id']));
        foreach (array_keys(self::SUBYACENTES) as $tabla) {
            Schema::table($tabla, function (Blueprint $table) use ($mysql, $tabla) {
                if ($mysql) {
                    $table->dropForeign("{$tabla}_ajuste_fk");
                }
                $table->dropIndex("{$tabla}_ajuste_idx");
            });
            Schema::table($tabla, fn (Blueprint $table) => $table->dropColumn('ajuste_poscierre_id'));
        }
        Schema::dropIfExists('ajustes_poscierre');
        Schema::dropIfExists('reaperturas_cierre_financiero');
        Schema::table('cierres_financieros', fn (Blueprint $table) => $table->unique('cerrada_operacion_id'));
        Schema::table('cierres_financieros', fn (Blueprint $table) => $table->dropUnique('cierres_financieros_vigencia_unique'));
        Schema::table('cierres_financieros', fn (Blueprint $table) => $table->dropColumn(['tipo', 'ciclo']));
    }

    private const TRIGGERS = [
        'cierres_financieros_b08r_insert', 'cierres_financieros_b08r_update', 'cierres_financieros_b08r_alta',
        'cierres_financieros_b08r_historia', 'cierres_financieros_b08r_confirmacion',
        'reaperturas_cierre_estado_insert', 'reaperturas_cierre_estado_update', 'reaperturas_cierre_alta', 'reaperturas_cierre_historia',
        'reaperturas_cierre_autorizacion', 'reaperturas_cierre_no_delete',
        'ajustes_poscierre_estado_insert', 'ajustes_poscierre_estado_update', 'ajustes_poscierre_alta', 'ajustes_poscierre_historia',
        'ajustes_poscierre_autorizacion', 'ajustes_poscierre_aplicacion', 'ajustes_poscierre_no_delete',
        'solicitudes_anulacion_pago_ajuste_alta', 'solicitudes_anulacion_pago_ajuste_historia',
        'reintegros_pago_ajuste_alta', 'reintegros_pago_ajuste_historia',
        'solicitudes_anulacion_gasto_ajuste_alta', 'solicitudes_anulacion_gasto_ajuste_historia',
    ];

    private function mysql(): bool
    {
        $driver = DB::connection($this->getConnection())->getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb', 'sqlite'], true)) {
            throw new RuntimeException('Motor no soportado para la reapertura y los ajustes poscierre.');
        }

        return $driver !== 'sqlite';
    }

    private function exacto(string $expr): string
    {
        return $this->mysql() ? "CAST({$expr} AS BINARY)" : $expr;
    }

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
    private function check(string $tabla, string $nombre, string $regla, string $mensaje): void
    {
        if ($this->mysql()) {
            DB::statement("ALTER TABLE {$tabla} ADD CONSTRAINT {$nombre}_check CHECK (".str_replace('NEW.', '', $regla).')');

            return;
        }
        foreach (['INSERT', 'UPDATE'] as $evento) {
            $trigger = "{$nombre}_".strtolower($evento);
            DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
            DB::unprepared("CREATE TRIGGER {$trigger} BEFORE {$evento} ON {$tabla} WHEN NOT ({$regla}) BEGIN SELECT RAISE(ABORT, '{$mensaje}'); END");
        }
    }

    /** Reaperturas autorizadas de la orden NEW.operacion_id (= ciclo vigente), opcionalmente sin contar la fila NEW. */
    private function reabiertos(bool $sinNueva = false): string
    {
        return "(SELECT COUNT(*) FROM reaperturas_cierre_financiero r WHERE r.operacion_id = NEW.operacion_id AND r.estado = 'autorizada'"
            .($sinNueva ? ' AND r.id <> NEW.id' : '').')';
    }

    private function terminal(): string
    {
        return "(SELECT {$this->exacto('o.estado')} FROM operaciones o WHERE o.id = NEW.operacion_id) IN ('finalizada','cancelada')";
    }

    /** NEW.cierre_financiero_id no es el cierre confirmado vigente de NEW.operacion_id. */
    private function cierreNoVigente(bool $sinNueva = false): string
    {
        $cierre = fn (string $campo) => "(SELECT c.{$campo} FROM cierres_financieros c WHERE c.id = NEW.cierre_financiero_id)";

        return "({$this->exacto($cierre('estado'))} <> 'confirmado' OR {$cierre('operacion_id')} <> NEW.operacion_id"
            ." OR {$cierre('ciclo')} <> {$this->reabiertos($sinNueva)})";
    }

    private function restriccionesCierre(): void
    {
        $tipo = $this->exacto('NEW.tipo');
        $this->check('cierres_financieros', 'cierres_financieros_b08r',
            "{$tipo} IN ('ordinario','cancelacion') AND NEW.ciclo >= 0 AND ({$tipo} = 'ordinario' OR NEW.justificacion_no_aplica IS NULL)",
            'cierre financiero inconsistente');
        $cancelada = "(SELECT {$this->exacto('o.estado')} FROM operaciones o WHERE o.id = NEW.operacion_id) = 'cancelada'";
        $coherente = "(({$tipo} = 'cancelacion' AND {$cancelada}) OR ({$tipo} = 'ordinario' AND NOT {$cancelada}))";
        // La solicitud nace en el ciclo actual de la orden y con el tipo que corresponde a su estado.
        $this->crear('cierres_financieros_b08r_alta', 'BEFORE INSERT ON cierres_financieros',
            "NEW.ciclo <> {$this->reabiertos()} OR NOT {$coherente}", 'solicitud de cierre inconsistente');
        $this->crear('cierres_financieros_b08r_historia', 'BEFORE UPDATE ON cierres_financieros',
            "{$this->distinto('tipo', true)} OR NEW.ciclo <> OLD.ciclo", 'solicitud de cierre inmutable');
        // Solo se confirma en el ciclo actual (con la unicidad por ciclo: un único cierre vigente por orden).
        $this->crear('cierres_financieros_b08r_confirmacion', 'BEFORE UPDATE ON cierres_financieros',
            "{$this->exacto('NEW.estado')} = 'confirmado' AND {$this->exacto('OLD.estado')} <> 'confirmado'"
            ." AND (NEW.ciclo <> {$this->reabiertos()} OR NOT {$coherente})", 'cierre financiero fuera de su ciclo');
    }

    private function restriccionesReapertura(): void
    {
        $t = 'reaperturas_cierre_financiero';
        $estado = $this->exacto('NEW.estado');
        $sinDecision = 'NEW.decidido_por_id IS NULL AND NEW.decidido_at IS NULL AND NEW.token_decision IS NULL'
            .' AND NEW.motivo_decision IS NULL AND NEW.excluye_confirmador IS NULL';
        $decision = 'NEW.decidido_por_id IS NOT NULL AND NEW.decidido_at IS NOT NULL AND NEW.token_decision IS NOT NULL'
            .' AND NEW.excluye_confirmador IS NOT NULL AND NEW.decidido_por_id <> NEW.solicitado_por_id';
        $sinRetiro = 'NEW.retirado_por_id IS NULL AND NEW.retirado_at IS NULL AND NEW.token_retiro IS NULL';
        $this->check($t, 'reaperturas_cierre_estado', "{$estado} IN ('solicitada','autorizada','denegada','retirada')"
            ." AND (({$estado} = 'solicitada' AND NEW.abierta_cierre_id = NEW.cierre_financiero_id AND NEW.reabierto_cierre_id IS NULL AND {$sinDecision} AND {$sinRetiro})"
            ." OR ({$estado} = 'autorizada' AND NEW.abierta_cierre_id IS NULL AND NEW.reabierto_cierre_id = NEW.cierre_financiero_id AND {$decision} AND {$sinRetiro})"
            ." OR ({$estado} = 'denegada' AND NEW.abierta_cierre_id IS NULL AND NEW.reabierto_cierre_id IS NULL AND {$decision}"
            ." AND NEW.motivo_decision IS NOT NULL AND {$sinRetiro})"
            ." OR ({$estado} = 'retirada' AND NEW.abierta_cierre_id IS NULL AND NEW.reabierto_cierre_id IS NULL AND {$sinDecision}"
            .' AND NEW.retirado_por_id IS NOT NULL AND NEW.retirado_at IS NOT NULL AND NEW.token_retiro IS NOT NULL))', 'reapertura inconsistente');
        // Nace solicitada, sobre el cierre vigente de una orden que todavía no es terminal.
        $this->crear('reaperturas_cierre_alta', "BEFORE INSERT ON {$t}", "{$estado} <> 'solicitada' OR {$this->cierreNoVigente()} OR {$this->terminal()}",
            'reapertura inconsistente');
        $this->crear('reaperturas_cierre_historia', "BEFORE UPDATE ON {$t}", "{$this->exacto('OLD.estado')} <> 'solicitada'"
            .' OR NEW.operacion_id <> OLD.operacion_id OR NEW.cierre_financiero_id <> OLD.cierre_financiero_id OR NEW.solicitado_por_id <> OLD.solicitado_por_id'
            ." OR {$this->distinto('motivo', true)} OR {$this->distinto('huella', true)} OR {$this->distinto('token_envio', true)}"
            ." OR (OLD.codigo IS NOT NULL AND {$this->distinto('codigo', true)})", 'reapertura inmutable');
        // Al autorizar se revalida en la base: el cierre sigue vigente y la orden no se finalizó ni se canceló.
        $this->crear('reaperturas_cierre_autorizacion', "BEFORE UPDATE ON {$t}", "{$estado} = 'autorizada' AND ({$this->cierreNoVigente(true)} OR {$this->terminal()})",
            'reapertura no admitida');
        $this->crear('reaperturas_cierre_no_delete', "BEFORE DELETE ON {$t}", '1 = 1', 'historial financiero protegido');
    }

    private function restriccionesAjuste(): void
    {
        $t = 'ajustes_poscierre';
        $estado = $this->exacto('NEW.estado');
        $acto = $this->exacto('NEW.acto');
        $sinDecision = 'NEW.decidido_por_id IS NULL AND NEW.decidido_at IS NULL AND NEW.token_decision IS NULL AND NEW.motivo_decision IS NULL'
            .' AND NEW.facultad_autorizacion IS NULL';
        $decision = 'NEW.decidido_por_id IS NOT NULL AND NEW.decidido_at IS NOT NULL AND NEW.token_decision IS NOT NULL'
            ." AND {$this->exacto('NEW.facultad_autorizacion')} IN ('conciliador','aprobador') AND NEW.decidido_por_id <> NEW.solicitado_por_id";
        $sinRetiro = 'NEW.retirado_por_id IS NULL AND NEW.retirado_at IS NULL AND NEW.token_retiro IS NULL';
        $this->check($t, 'ajustes_poscierre_estado', "{$estado} IN ('solicitado','autorizado','aplicado','denegado','retirado')"
            ." AND (({$acto} IN ('anulacion_pago','reintegro_pago') AND NEW.pago_id IS NOT NULL AND NEW.gasto_id IS NULL)"
            ." OR ({$acto} = 'anulacion_gasto' AND NEW.gasto_id IS NOT NULL AND NEW.pago_id IS NULL))"
            ." AND (({$estado} IN ('solicitado','autorizado') AND NEW.abierto_clave IS NOT NULL) OR ({$estado} NOT IN ('solicitado','autorizado') AND NEW.abierto_clave IS NULL))"
            ." AND (({$estado} = 'solicitado' AND {$sinDecision} AND {$sinRetiro} AND NEW.aplicado_at IS NULL)"
            ." OR ({$estado} = 'autorizado' AND {$decision} AND {$sinRetiro} AND NEW.aplicado_at IS NULL)"
            ." OR ({$estado} = 'aplicado' AND {$decision} AND {$sinRetiro} AND NEW.aplicado_at IS NOT NULL)"
            ." OR ({$estado} = 'denegado' AND {$decision} AND NEW.motivo_decision IS NOT NULL AND {$sinRetiro} AND NEW.aplicado_at IS NULL)"
            ." OR ({$estado} = 'retirado' AND {$sinDecision} AND NEW.aplicado_at IS NULL"
            .' AND NEW.retirado_por_id IS NOT NULL AND NEW.retirado_at IS NOT NULL AND NEW.token_retiro IS NOT NULL))', 'ajuste poscierre inconsistente');
        $clave = $this->mysql() ? "CONCAT(NEW.acto, ':', COALESCE(NEW.pago_id, NEW.gasto_id))" : "NEW.acto || ':' || COALESCE(NEW.pago_id, NEW.gasto_id)";
        $ajeno = '(NEW.pago_id IS NOT NULL AND (SELECT p.operacion_id FROM pagos p WHERE p.id = NEW.pago_id) <> NEW.operacion_id)'
            .' OR (NEW.gasto_id IS NOT NULL AND (SELECT g.operacion_id FROM gastos g WHERE g.id = NEW.gasto_id) <> NEW.operacion_id)';
        // Nace solicitado sobre el cierre vigente de una orden terminal, con su clave única y un objetivo de la misma orden.
        $this->crear('ajustes_poscierre_alta', "BEFORE INSERT ON {$t}", "{$estado} <> 'solicitado' OR {$this->exacto('NEW.abierto_clave')} <> {$this->exacto($clave)}"
            ." OR {$this->cierreNoVigente()} OR NOT {$this->terminal()} OR {$ajeno}", 'ajuste poscierre inconsistente');
        $contenido = 'NEW.operacion_id <> OLD.operacion_id OR NEW.cierre_financiero_id <> OLD.cierre_financiero_id OR NEW.solicitado_por_id <> OLD.solicitado_por_id'
            ." OR {$this->distinto('acto', true)} OR {$this->distinto('pago_id')} OR {$this->distinto('gasto_id')}"
            ." OR {$this->distinto('motivo', true)} OR {$this->distinto('huella', true)} OR {$this->distinto('token_envio', true)}"
            ." OR (OLD.codigo IS NOT NULL AND {$this->distinto('codigo', true)})";
        $decisionFija = "{$this->distinto('decidido_por_id')} OR {$this->distinto('decidido_at')} OR {$this->distinto('token_decision', true)}"
            ." OR {$this->distinto('facultad_autorizacion', true)} OR {$this->distinto('motivo_decision', true)}";
        $viejo = $this->exacto('OLD.estado');
        $this->crear('ajustes_poscierre_historia', "BEFORE UPDATE ON {$t}", "{$viejo} NOT IN ('solicitado','autorizado') OR {$contenido}"
            ." OR ({$viejo} = 'autorizado' AND ({$estado} <> 'aplicado' OR {$decisionFija}))", 'ajuste poscierre inmutable');
        $this->crear('ajustes_poscierre_autorizacion', "BEFORE UPDATE ON {$t}", "{$estado} = 'autorizado' AND {$viejo} = 'solicitado'"
            ." AND ({$this->cierreNoVigente()} OR NOT {$this->terminal()})", 'ajuste poscierre no admitido');
        // Aplicado solo cuando el acto subyacente que lo usa quedó autorizado.
        $aplicados = [];
        foreach (self::SUBYACENTES as $tabla => $s) {
            $aplicados[] = "EXISTS (SELECT 1 FROM {$tabla} s WHERE s.ajuste_poscierre_id = NEW.id AND s.estado = '{$s['autorizado']}')";
        }
        $this->crear('ajustes_poscierre_aplicacion', "BEFORE UPDATE ON {$t}", "{$estado} = 'aplicado' AND {$viejo} <> 'aplicado'"
            .' AND NOT ('.implode(' OR ', $aplicados).')', 'ajuste poscierre sin acto autorizado');
        $this->crear('ajustes_poscierre_no_delete', "BEFORE DELETE ON {$t}", '1 = 1', 'historial financiero protegido');

        // El acto subyacente solo se enlaza a un ajuste autorizado de su mismo acto y objetivo; el enlace es inmutable.
        foreach (self::SUBYACENTES as $tabla => $s) {
            $this->crear("{$tabla}_ajuste_alta", "BEFORE INSERT ON {$tabla}", 'NEW.ajuste_poscierre_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM ajustes_poscierre a'
                ." WHERE a.id = NEW.ajuste_poscierre_id AND a.estado = 'autorizado' AND a.acto = '{$s['acto']}' AND a.{$s['objetivo']} = NEW.{$s['objetivo']})",
                'acto poscierre sin ajuste autorizado');
            $this->crear("{$tabla}_ajuste_historia", "BEFORE UPDATE ON {$tabla}", $this->distinto('ajuste_poscierre_id'), 'acto poscierre inmutable');
        }
    }

    /** Evidencia: exactamente un acto; con $ampliada admite también la reapertura y el ajuste poscierre. */
    private function evidencia(bool $ampliada): void
    {
        $actos = ['solicitud_anulacion_pago_id', 'reintegro_pago_id', 'solicitud_cierre_compromiso_id'];
        if ($ampliada) {
            $actos = [...$actos, 'reapertura_cierre_financiero_id', 'ajuste_poscierre_id'];
        }
        $uno = '('.implode(' + ', array_map(fn ($c) => "(NEW.{$c} IS NOT NULL)", $actos)).') = 1 AND NEW.tamano > 0';
        if ($this->mysql()) {
            DB::statement('ALTER TABLE evidencias_correccion_economica DROP CHECK evidencias_correccion_check');
            DB::statement('ALTER TABLE evidencias_correccion_economica ADD CONSTRAINT evidencias_correccion_check CHECK ('.str_replace('NEW.', '', $uno).')');
        } else {
            $this->crear('evidencias_correccion_estado_insert', 'BEFORE INSERT ON evidencias_correccion_economica', "NOT ({$uno})", 'evidencia inconsistente');
        }
    }
};
