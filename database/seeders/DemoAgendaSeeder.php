<?php

namespace Database\Seeders;

use App\Actions\Mantenimientos\GestionMantenimientos;
use App\Actions\Mantenimientos\GestionTareasTrabajo;
use App\Enums\EstadoTareaTrabajo;
use App\Models\Activo;
use App\Models\Mantenimiento;
use App\Models\Proceso;
use App\Models\User;
use App\Policies\MantenimientoPolicy;
use App\Support\Organizacion\AlcanceInfraestructura;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Agenda demostrativa móvil (aditiva e idempotente): rutinas semanales con una tarea por día hábil para cada persona
 * que ejecuta trabajo (Operadores y Supervisores), desde la semana anterior hasta SEMANAS semanas adelante, para que
 * «¿Qué vas a trabajar hoy?», Tareas, Mantenimientos y el panel tengan siempre contenido en la fecha de la demostración.
 * Volver a ejecutarla solo añade las semanas que falten; nunca modifica ni elimina registros existentes. Todo se crea
 * mediante las acciones de la aplicación (Policies, validaciones y auditoría), con el Supervisor del área como autor.
 */
class DemoAgendaSeeder extends Seeder
{
    /** Semanas futuras que se aseguran a partir de la semana actual. */
    public const SEMANAS = 10;

    private const TAREAS = [
        'Ronda de inspección visual y registro de novedades',
        'Verificación de parámetros de operación',
        'Limpieza y ajuste de conexiones',
        'Revisión de alarmas y pruebas de funcionamiento',
        'Cierre semanal: reporte de hallazgos al Supervisor',
    ];

    public function run(): void
    {
        if (app()->environment('production') || ! config('demo.seed_autorizado')) {
            throw new RuntimeException('La carga demostrativa requiere un entorno no productivo y autorización explícita.');
        }
        $hoy = CarbonImmutable::now(Zona::ZONA)->startOfDay();
        $gestion = app(GestionMantenimientos::class);
        $tareas = app(GestionTareasTrabajo::class);
        $politica = app(MantenimientoPolicy::class);

        // El segundo Auditor de demostración consulta un proceso para que sus pantallas no queden vacías.
        $auditor2 = User::query()->where('email', 'auditor2@demo.sigo')->first();
        $hidro = Proceso::query()->where('codigo', 'DEMO-HIDRO')->first();
        if ($auditor2 && $hidro) {
            $hidro->usuarios()->syncWithoutDetaching([$auditor2->id => ['activo' => true]]);
        }

        $ejecutores = User::query()->where('activo', true)->where('email', 'like', '%@demo.sigo')
            ->whereIn('rol', ['operador', 'supervisor'])->orderBy('id')->get();
        $supervisores = $ejecutores->where('rol', 'supervisor')->values();
        $activos = Activo::query()->with('proceso')->where('activo', true)->orderBy('id')->get();

        foreach ($ejecutores as $indice => $ejecutor) {
            // Un activo de una infraestructura donde trabaja el ejecutor (la suya si es Supervisor) que gestione algún Supervisor.
            $propias = $ejecutor->rol === 'supervisor' ? app(AlcanceInfraestructura::class)->gestionadas($ejecutor) : app(AlcanceInfraestructura::class)->deTrabajo($ejecutor);
            $candidatos = $activos->filter(fn (Activo $a) => in_array((int) $a->infraestructura_id, $propias, true))->values();
            $par = null;
            foreach ($candidatos->slice($indice % max(1, $candidatos->count()))->concat($candidatos) as $activo) {
                $gestor = $ejecutor->rol === 'supervisor' && $politica->gestionaActivo($ejecutor, $activo)
                    ? $ejecutor : $supervisores->first(fn (User $s) => $politica->gestionaActivo($s, $activo));
                if ($gestor) {
                    $par = [$activo, $gestor];
                    break;
                }
            }
            if ($par === null) {
                continue;
            }
            [$activo, $gestor] = $par;

            for ($s = -1; $s <= self::SEMANAS; $s++) {
                $lunes = $hoy->startOfWeek()->addWeeks($s);
                $nombre = 'Rutina operativa semana '.$lunes->format('o-\WW').' · '.$ejecutor->name.' (demo)';
                if (Mantenimiento::withTrashed()->where('activo_id', $activo->id)->where('nombre', $nombre)->exists()) {
                    continue;
                }
                $m = $gestion->crear($gestor, ['activo_id' => $activo->id, 'tipo' => 'preventivo', 'nombre' => $nombre,
                    'periodicidad' => 'unica', 'fecha_programada' => $lunes->toDateString(), 'responsable_id' => $ejecutor->id,
                    'descripcion' => 'Rutina semanal demostrativa con una tarea por día hábil.',
                    'recursos_utilizados' => 'Herramienta básica, EPP y lista de verificación']);
                if ($s === -1) {
                    $gestion->cambiarEstado($gestor, $m, 'aprobado', 'Rutina aprobada (demo)');
                }
                foreach (self::TAREAS as $dia => $descripcion) {
                    $fecha = $lunes->addDays($dia);
                    $t = $tareas->crearEnMantenimiento($gestor, $m, ['descripcion' => $descripcion.' (demo)',
                        'responsable_id' => $ejecutor->id, 'fecha_prevista' => $fecha->toDateString()]);
                    // La semana anterior queda casi completa (una tarea atrasada) para mostrar avance y atrasos reales.
                    if ($s === -1 && $dia < 4) {
                        $tareas->avanzar($ejecutor, $t, EstadoTareaTrabajo::Completada->value, 'Realizado sin novedades (demo)', null);
                    }
                }
                if ($s === -1) {
                    $gestion->cambiarEstado($ejecutor, $m, 'en_ejecucion', 'Rutina iniciada (demo)');
                }
            }
        }
    }
}
