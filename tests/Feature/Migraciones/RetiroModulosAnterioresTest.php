<?php

namespace Tests\Feature\Migraciones;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * Migración destructiva final (primera parte): se aplica sobre una base con datos de los módulos anteriores y conserva
 * lo que la versión reducida usa. Sin RefreshDatabase: la base se migra por partes.
 */
class RetiroModulosAnterioresTest extends TestCase
{
    private const MIGRACION = '2029_01_13_000001_retirar_modulos_anteriores.php';

    private int $usuario;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('db:wipe', ['--force' => true]);
        $anteriores = collect(glob(database_path('migrations/*.php')))->reject(fn (string $f) => str_ends_with($f, self::MIGRACION))->values()->all();
        $this->assertSame(0, Artisan::call('migrate', ['--path' => $anteriores, '--realpath' => true, '--force' => true]));
        $this->usuario = DB::table('users')->insertGetId(['name' => 'Supervisora', 'email' => 'sup@ejemplo.test', 'password' => 'x',
            'rol' => 'supervisor', 'activo' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function retirar(): int
    {
        return Artisan::call('migrate', ['--path' => [database_path('migrations/'.self::MIGRACION)], '--realpath' => true, '--force' => true]);
    }

    /** Filas que citan entidades anteriores, insertadas sin comprobar claves foráneas (esas tablas se retiran). */
    private function sinClaves(callable $insertar): void
    {
        DB::statement('PRAGMA foreign_keys = OFF');
        try {
            $insertar();
        } finally {
            DB::statement('PRAGMA foreign_keys = ON');
        }
    }

    private function tarea(array $datos): int
    {
        return DB::table('tareas_trabajo')->insertGetId($datos + ['descripcion' => 'Tarea', 'responsable_id' => $this->usuario,
            'fecha_prevista' => '2027-05-03', 'estado' => 'pendiente', 'creado_por_id' => $this->usuario, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_retira_tablas_y_referencias_y_conserva_lo_vigente(): void
    {
        $this->sinClaves(function (): void {
            $anterior = $this->tarea(['proyecto_id' => 900, 'descripcion' => 'Tarea de obra anterior']);
            DB::table('tarea_trabajo_operador')->insert(['tarea_trabajo_id' => $anterior, 'user_id' => $this->usuario, 'asignado_por_id' => $this->usuario]);
            DB::table('registros_tiempo')->insert(['user_id' => $this->usuario, 'tarea_trabajo_id' => $anterior, 'proyecto_id' => 900,
                'inicio' => now(), 'token_envio' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
            DB::table('eventos_mantenimiento')->insert(['accion' => 'tarea.creada', 'detalle' => 'Tarea de obra anterior',
                'tarea_trabajo_id' => $anterior, 'proyecto_id' => 900, 'created_at' => now()]);
            DB::table('codigos_qr')->insert(['token' => str_repeat('r', 43), 'recurso_id' => 77, 'clave_vigente' => 'recurso:77',
                'estado' => 'vigente', 'generado_por_id' => $this->usuario, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('movimientos_presupuesto')->insert(['presupuesto_anual_id' => 1, 'origen' => 'proyecto', 'proyecto_id' => 900,
                'tipo' => 'gasto', 'descripcion' => 'Gasto de obra anterior', 'fecha' => '2027-05-03', 'monto' => '100.00', 'moneda_id' => 1,
                'registrado_por_id' => $this->usuario, 'created_at' => now(), 'updated_at' => now()]);
        });
        $eventosAuditoria = DB::table('eventos_auditoria')->count();

        $this->assertSame(0, $this->retirar());

        foreach (['operaciones', 'actividades', 'tareas', 'proyectos', 'contratos', 'recursos', 'reservas_recursos', 'planes_mantenimiento',
            'catalogo_actividades', 'presupuestos', 'gastos', 'pagos', 'cuadrillas', 'inspecciones', 'politicas_sla', 'encuestas_ticket'] as $tabla) {
            $this->assertFalse(Schema::hasTable($tabla), $tabla);
        }
        foreach (['tareas_trabajo' => ['proyecto_id', 'actividad_id'], 'movimientos_material' => ['actividad_id'],
            'lecturas_medidor' => ['operacion_id', 'intervencion_mantenimiento_id'], 'alertas_condicion' => ['operacion_id'],
            'eventos_mantenimiento' => ['proyecto_id'], 'movimientos_presupuesto' => ['proyecto_id'], 'registros_tiempo' => ['proyecto_id'],
            'prestamos_operador' => ['proyecto_id'], 'mantenimientos' => ['catalogo_actividad_id'], 'codigos_qr' => ['recurso_id']] as $tabla => $columnas) {
            foreach ($columnas as $columna) {
                $this->assertFalse(Schema::hasColumn($tabla, $columna), "{$tabla}.{$columna}");
            }
        }
        $this->assertTrue(Schema::hasColumn('prestamos_operador', 'proyecto_infraestructura_id'));
        foreach (['areas', 'procesos', 'subareas', 'mantenimientos', 'tareas_trabajo', 'proyectos_infraestructura', 'tickets', 'materiales'] as $tabla) {
            $this->assertTrue(Schema::hasTable($tabla), $tabla);
        }

        // Datos: tareas de proyectos anteriores fuera, con su tiempo y operadores; eventos y movimientos conservados.
        $this->assertSame([0, 0, 0], [DB::table('tareas_trabajo')->count(), DB::table('tarea_trabajo_operador')->count(), DB::table('registros_tiempo')->count()]);
        $evento = DB::table('eventos_mantenimiento')->sole();
        $this->assertSame(['Tarea de obra anterior', null], [$evento->detalle, $evento->tarea_trabajo_id]);
        $this->assertSame('Gasto de obra anterior', DB::table('movimientos_presupuesto')->where('origen', 'proyecto')->value('descripcion'));
        $this->assertSame(0, DB::table('codigos_qr')->count());
        $this->assertSame($eventosAuditoria, DB::table('eventos_auditoria')->count(), 'La bitácora no se toca.');
        // El movimiento de prueba usa un ejercicio y una moneda ficticios; el resto queda sin referencias huérfanas.
        $this->assertSame([], array_values(array_filter(DB::select('PRAGMA foreign_key_check'), fn ($f) => $f->table !== 'movimientos_presupuesto')));

        // El QR solo admite un activo y un estado coherente.
        $this->expectException(QueryException::class);
        DB::table('codigos_qr')->insert(['token' => str_repeat('s', 43), 'clave_vigente' => 'activo:1', 'estado' => 'vigente',
            'generado_por_id' => $this->usuario, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_solicitudes_de_material_de_tareas_anteriores_detienen_la_migracion_sin_cambios(): void
    {
        $this->sinClaves(function (): void {
            $anterior = $this->tarea(['proyecto_id' => 900]);
            DB::table('solicitudes_material')->insert(['tarea_trabajo_id' => $anterior, 'mantenimiento_id' => 1, 'solicitado_por_id' => $this->usuario,
                'estado' => 'solicitada', 'token_envio' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        });

        try {
            $this->retirar();
            $this->fail('La migración debía detenerse.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('solicitudes de material de tareas de proyectos anteriores', $e->getMessage());
        }
        $this->assertTrue(Schema::hasTable('operaciones'));
        $this->assertTrue(Schema::hasColumn('tareas_trabajo', 'proyecto_id'));
        $this->assertSame(1, DB::table('tareas_trabajo')->count());
        $this->assertFalse(DB::table('migrations')->where('migration', str_replace('.php', '', self::MIGRACION))->exists());
    }
}
