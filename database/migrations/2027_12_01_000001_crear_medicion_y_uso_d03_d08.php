<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 4 (D-03/D-08, brecha B-10): medidores, lecturas, programación por uso y alertas de condición.
 *
 * Aditiva y compatible:
 * - variables_medicion: catálogo cerrado administrable. Conserva el código estable `horas_funcionamiento` que ya
 *   usan plantillas y planes (columna `uso_unidad`), de modo que ningún registro existente cambia.
 * - medidores y lecturas_medidor: uso acumulado (alimenta D-08) o condición (informativo). Las lecturas nunca se
 *   borran; una corrección es otra lectura que referencia a la original.
 * - ciclos_mantenimiento: referencia de uso de cada plan (lectura inicial aprobada o lectura de la intervención
 *   conforme). Un solo ciclo no cerrado por plan (UNIQUE abierto_plan_id).
 * - ocurrencias_mantenimiento: se añade la clave del hito (`clave_hito`). La UNIQUE (plan, fecha) se sustituye por
 *   UNIQUE (plan, clave_hito): las ocurrencias por tiempo conservan su clave `tiempo:AAAA-MM-DD` (se rellena para las
 *   existentes, sin otra modificación) y los hitos de uso se identifican por plan, ciclo e hito (D-08 §3.1).
 * - alertas_condicion y seguimientos: alertas internas con decisión humana; nunca generan trabajo (D-08 §3.3).
 *
 * down() se niega si existen datos nuevos: la reversión no es un método de conservación.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('variables_medicion', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 40)->unique('var_med_codigo_unique');
            $table->string('nombre', 80);
            $table->string('unidad', 20);
            $table->string('tipo', 20);                          // TipoVariableMedicion
            $table->unsignedTinyInteger('decimales')->default(0);
            $table->string('descripcion', 500)->nullable();
            $table->boolean('activo')->default(true);
            $table->foreignId('creado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        $ahora = now();
        DB::table('variables_medicion')->insert([
            ['codigo' => 'horas_funcionamiento', 'nombre' => 'Horas de funcionamiento', 'unidad' => 'h', 'tipo' => 'uso_acumulado', 'decimales' => 1],
            ['codigo' => 'kilometraje', 'nombre' => 'Kilometraje', 'unidad' => 'km', 'tipo' => 'uso_acumulado', 'decimales' => 1],
            ['codigo' => 'temperatura', 'nombre' => 'Temperatura', 'unidad' => '°C', 'tipo' => 'condicion', 'decimales' => 1],
            ['codigo' => 'presion', 'nombre' => 'Presión', 'unidad' => 'kPa', 'tipo' => 'condicion', 'decimales' => 1],
            // D-03 §2.2: incluida «si existe medición confiable» (pendiente de ratificar); el Administrador puede desactivarla.
            ['codigo' => 'vibracion', 'nombre' => 'Vibración', 'unidad' => 'mm/s RMS', 'tipo' => 'condicion', 'decimales' => 2],
        ]);
        DB::table('variables_medicion')->update(['activo' => true, 'created_at' => $ahora, 'updated_at' => $ahora]);

        Schema::create('medidores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('activo_id')->constrained('activos')->restrictOnDelete();
            $table->foreignId('variable_medicion_id')->constrained('variables_medicion')->restrictOnDelete();
            $table->string('nombre', 80);
            $table->boolean('activo')->default(true);
            // Instante de instalación (UTC): no se admiten lecturas medidas antes de él.
            $table->timestamp('instalado_at');
            // Sustitución o reinicio (D-03 §2.1): el uso equivalente del medidor nuevo continúa el del anterior.
            // equivalente = base_acumulado + (valor − base_valor). En un medidor original ambos son 0 (identidad).
            $table->foreignId('reemplaza_medidor_id')->nullable()->unique('medidores_reemplaza_unique')->constrained('medidores')->restrictOnDelete();
            $table->decimal('base_valor', 16, 3)->default(0);
            $table->decimal('base_acumulado', 16, 3)->default(0);
            // Regla de condición por medidor (D-08 §3.3); sin límites universales.
            $table->decimal('umbral_minimo', 16, 3)->nullable();
            $table->decimal('umbral_maximo', 16, 3)->nullable();
            $table->timestamp('retirado_at')->nullable();
            $table->foreignId('retirado_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('creado_por_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['activo_id', 'activo'], 'medidores_activo_index');
        });

        Schema::create('lecturas_medidor', function (Blueprint $table) {
            $table->id();
            $table->foreignId('medidor_id')->constrained('medidores')->restrictOnDelete();
            $table->foreignId('activo_id')->constrained('activos')->restrictOnDelete();
            $table->decimal('valor', 16, 3);
            $table->decimal('valor_equivalente', 16, 3)->nullable();   // solo uso acumulado
            $table->timestamp('medido_at');                             // instante real de medición (UTC)
            $table->timestamp('registrado_at');                         // instante de registro (UTC)
            $table->foreignId('registrado_por_id')->constrained('users')->restrictOnDelete();
            $table->string('origen', 20);                               // OrigenLectura
            $table->foreignId('operacion_id')->nullable()->constrained('operaciones')->restrictOnDelete();
            $table->foreignId('intervencion_mantenimiento_id')->nullable()->unique('lect_med_intervencion_unique')
                ->constrained('intervenciones_mantenimiento')->restrictOnDelete();
            $table->string('estado', 20);                               // EstadoLectura
            $table->json('motivos_revision')->nullable();               // claves estables, sin textos libres
            $table->foreignId('revisada_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('revisada_at')->nullable();
            $table->string('motivo_decision', 500)->nullable();
            $table->foreignId('corrige_lectura_id')->nullable()->unique('lect_med_corrige_unique')->constrained('lecturas_medidor')->restrictOnDelete();
            // CR-1: motivo de la corrección, en la lectura nueva; la original conserva intacta su decisión de revisión.
            $table->string('motivo_correccion', 500)->nullable();
            $table->string('observaciones', 1000)->nullable();
            $table->string('token_envio', 64)->nullable()->unique('lect_med_token_unique');
            $table->string('huella_envio', 64)->nullable();
            // Marca de procesamiento de efectos (programación por uso y alertas): una lectura se procesa una vez.
            $table->timestamp('efectos_at')->nullable();
            $table->timestamps();
            $table->index(['medidor_id', 'estado', 'medido_at'], 'lect_med_medidor_index');
            $table->index(['activo_id', 'medido_at'], 'lect_med_activo_index');
            $table->index(['estado', 'registrado_at'], 'lect_med_estado_index');
        });

        Schema::create('ciclos_mantenimiento', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_mantenimiento_id')->constrained('planes_mantenimiento')->restrictOnDelete();
            $table->unsignedInteger('numero');
            $table->foreignId('medidor_id')->constrained('medidores')->restrictOnDelete();
            $table->string('origen', 20);                               // lectura_inicial | intervencion
            $table->foreignId('lectura_referencia_id')->nullable()->constrained('lecturas_medidor')->restrictOnDelete();
            $table->decimal('referencia_equivalente', 16, 3)->nullable();
            $table->date('fecha_base')->nullable();                     // tiempo + uso: base del criterio de tiempo
            $table->foreignId('intervencion_mantenimiento_id')->nullable()->constrained('intervenciones_mantenimiento')->restrictOnDelete();
            $table->foreignId('aprobada_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('aprobada_at')->nullable();
            $table->string('estado', 25);                               // EstadoCicloMantenimiento
            $table->unsignedBigInteger('abierto_plan_id')->nullable()->unique('ciclos_mnt_abierto_unique');
            $table->string('motivo_cierre', 30)->nullable();
            $table->foreignId('cerrado_por_intervencion_id')->nullable()->constrained('intervenciones_mantenimiento')->restrictOnDelete();
            $table->timestamp('cerrado_at')->nullable();
            $table->timestamps();
            $table->unique(['plan_mantenimiento_id', 'numero'], 'ciclos_mnt_plan_numero_unique');
        });

        Schema::table('planes_mantenimiento', function (Blueprint $table) {
            $table->foreignId('medidor_id')->nullable()->after('uso_unidad');
            $table->index('medidor_id', 'planes_mnt_medidor_index');
            $table->foreign('medidor_id', 'planes_mnt_medidor_foreign')->references('id')->on('medidores')->restrictOnDelete();
        });

        Schema::table('ocurrencias_mantenimiento', function (Blueprint $table) {
            $table->string('criterio', 10)->default('tiempo')->after('fecha_programada');
            $table->string('clave_hito', 60)->nullable()->after('criterio');
            $table->foreignId('ciclo_mantenimiento_id')->nullable()->after('clave_hito');
            $table->unsignedInteger('hito')->nullable()->after('ciclo_mantenimiento_id');
            $table->string('criterio_alcanzado', 10)->nullable()->after('hito');
            $table->decimal('umbral_uso', 16, 3)->nullable()->after('criterio_alcanzado');
            $table->foreignId('lectura_medidor_id')->nullable()->after('umbral_uso');
            $table->index('ciclo_mantenimiento_id', 'ocurr_mnt_ciclo_index');
            $table->foreign('ciclo_mantenimiento_id', 'ocurr_mnt_ciclo_foreign')->references('id')->on('ciclos_mantenimiento')->restrictOnDelete();
            $table->foreign('lectura_medidor_id', 'ocurr_mnt_lectura_foreign')->references('id')->on('lecturas_medidor')->restrictOnDelete();
        });
        // Correspondencia revisada y determinista: cada ocurrencia existente es por tiempo y su hito es su fecha.
        DB::table('ocurrencias_mantenimiento')->orderBy('id')->select(['id', 'fecha_programada'])->chunkById(500, function ($filas) {
            foreach ($filas as $fila) {
                DB::table('ocurrencias_mantenimiento')->where('id', $fila->id)
                    ->update(['clave_hito' => 'tiempo:'.substr((string) $fila->fecha_programada, 0, 10)]);
            }
        });
        // Toda ocurrencia tiene clave de hito: sin ella la UNIQUE no protegería la fila (NULL no colisiona).
        Schema::table('ocurrencias_mantenimiento', function (Blueprint $table) {
            $table->string('clave_hito', 60)->nullable(false)->change();
        });
        // Primero la UNIQUE nueva (que también indexa plan_mantenimiento_id para su clave foránea) y después se retira la anterior.
        Schema::table('ocurrencias_mantenimiento', function (Blueprint $table) {
            $table->unique(['plan_mantenimiento_id', 'clave_hito'], 'ocurr_mnt_plan_hito_unique');
        });
        Schema::table('ocurrencias_mantenimiento', function (Blueprint $table) {
            $table->dropUnique('ocurr_mnt_plan_fecha_unique');
            $table->index(['plan_mantenimiento_id', 'fecha_programada'], 'ocurr_mnt_plan_fecha_index');
        });

        Schema::create('alertas_condicion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('medidor_id')->constrained('medidores')->restrictOnDelete();
            $table->foreignId('activo_id')->constrained('activos')->restrictOnDelete();
            $table->foreignId('variable_medicion_id')->constrained('variables_medicion')->restrictOnDelete();
            $table->foreignId('lectura_medidor_id')->unique('alertas_cond_lectura_unique')->constrained('lecturas_medidor')->restrictOnDelete();
            $table->foreignId('ultima_lectura_id')->nullable()->constrained('lecturas_medidor')->restrictOnDelete();
            $table->unsignedInteger('lecturas_asociadas')->default(1);
            $table->decimal('valor', 16, 3);
            $table->string('condicion', 20);                            // CondicionAlerta
            $table->decimal('umbral', 16, 3);                           // copia de la regla vigente al generarse
            $table->timestamp('medido_at');
            $table->string('estado', 20);                               // EstadoAlertaCondicion
            // Una sola alerta abierta por medidor y condición: lecturas repetidas fuera de rango se asocian a ella.
            $table->string('abierta_clave', 60)->nullable()->unique('alertas_cond_abierta_unique');
            $table->foreignId('decidida_por_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decidida_at')->nullable();
            $table->string('motivo_decision', 1000)->nullable();
            $table->foreignId('ticket_id')->nullable()->constrained('tickets')->restrictOnDelete();
            $table->foreignId('operacion_id')->nullable()->constrained('operaciones')->restrictOnDelete();
            $table->timestamps();
            $table->index(['activo_id', 'estado'], 'alertas_cond_activo_index');
            $table->index(['estado', 'created_at'], 'alertas_cond_estado_index');
        });

        Schema::create('seguimientos_alerta_condicion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('alerta_condicion_id')->constrained('alertas_condicion')->restrictOnDelete();
            $table->foreignId('autor_id')->constrained('users')->restrictOnDelete();
            $table->string('tipo', 20);                                 // nota | decision
            $table->string('texto', 1000);
            $table->timestamp('created_at');
            $table->index(['alerta_condicion_id', 'created_at'], 'seg_alerta_cond_index');
        });
    }

    public function down(): void
    {
        foreach (['seguimientos_alerta_condicion', 'alertas_condicion', 'ciclos_mantenimiento', 'lecturas_medidor', 'medidores'] as $tabla) {
            if (Schema::hasTable($tabla) && DB::table($tabla)->exists()) {
                throw new RuntimeException("La tabla {$tabla} contiene registros: no se revierte. Usa una migración correctiva hacia delante.");
            }
        }
        if (DB::table('ocurrencias_mantenimiento')->where('criterio', '!=', 'tiempo')->exists()) {
            throw new RuntimeException('Hay ocurrencias por uso: no se revierte.');
        }
        // Variables creadas por el Administrador: no se pierden en silencio.
        if (Schema::hasTable('variables_medicion') && DB::table('variables_medicion')
            ->whereNotIn('codigo', ['horas_funcionamiento', 'kilometraje', 'temperatura', 'presion', 'vibracion'])->exists()) {
            throw new RuntimeException('El catálogo de variables tiene altas propias: no se revierte.');
        }
        // Sin historial de la Fase 4 (solo ocurrencias por tiempo, cuya clave equivale a la fecha): se restaura la
        // UNIQUE (plan, fecha) antes de retirar la de hito, y después se retiran columnas y tablas por dependencia.
        Schema::table('ocurrencias_mantenimiento', function (Blueprint $table) {
            $table->dropIndex('ocurr_mnt_plan_fecha_index');
            $table->unique(['plan_mantenimiento_id', 'fecha_programada'], 'ocurr_mnt_plan_fecha_unique');
        });
        // Mismo criterio que M6.2: por nombre en MySQL/Percona, por columnas en SQLite.
        $porNombre = DB::connection($this->getConnection())->getDriverName() !== 'sqlite';
        Schema::table('ocurrencias_mantenimiento', function (Blueprint $table) use ($porNombre) {
            $table->dropUnique('ocurr_mnt_plan_hito_unique');
            $table->dropForeign($porNombre ? 'ocurr_mnt_ciclo_foreign' : ['ciclo_mantenimiento_id']);
            $table->dropForeign($porNombre ? 'ocurr_mnt_lectura_foreign' : ['lectura_medidor_id']);
            $table->dropIndex('ocurr_mnt_ciclo_index');
        });
        Schema::table('ocurrencias_mantenimiento', function (Blueprint $table) {
            $table->dropColumn(['criterio', 'clave_hito', 'ciclo_mantenimiento_id', 'hito', 'criterio_alcanzado', 'umbral_uso', 'lectura_medidor_id']);
        });
        Schema::table('planes_mantenimiento', function (Blueprint $table) use ($porNombre) {
            $table->dropForeign($porNombre ? 'planes_mnt_medidor_foreign' : ['medidor_id']);
            $table->dropIndex('planes_mnt_medidor_index');
        });
        Schema::table('planes_mantenimiento', function (Blueprint $table) {
            $table->dropColumn('medidor_id');
        });
        foreach (['seguimientos_alerta_condicion', 'alertas_condicion', 'ciclos_mantenimiento', 'lecturas_medidor', 'medidores', 'variables_medicion'] as $tabla) {
            Schema::dropIfExists($tabla);
        }
    }
};
