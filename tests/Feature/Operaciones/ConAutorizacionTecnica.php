<?php

namespace Tests\Feature\Operaciones;

use App\Enums\EstadoActividad;
use App\Enums\EstadoSolicitudAutorizacion;
use App\Enums\EstadoTarea;
use App\Enums\TipoAutorizacion;
use App\Models\Actividad;
use App\Models\Operacion;
use App\Models\SolicitudAutorizacion;
use App\Models\User;
use App\Queries\Operaciones\AutorizacionOrden;

/**
 * M5.3: atajo para pruebas del ciclo de vida anterior a M5.3. Registra una autorización técnica aprobada
 * sobre el alcance vigente para que la orden pueda iniciar su ejecución. El flujo real (solicitud,
 * aprobadores designados, separación de funciones) se prueba por HTTP en AutorizacionOrdenesTest.
 */
trait ConAutorizacionTecnica
{
    protected function autorizarAlcanceVigente(Operacion $operacion): SolicitudAutorizacion
    {
        $operacion = $operacion->fresh();
        $servicio = app(AutorizacionOrden::class);
        $alcance = $servicio->alcance($operacion);
        $numero = (int) $operacion->solicitudesAutorizacion()->max('numero') + 1;

        return $operacion->solicitudesAutorizacion()->forceCreate([
            'tipo' => TipoAutorizacion::Tecnica,
            'numero' => $numero,
            'estado' => EstadoSolicitudAutorizacion::Aprobada,
            'huella' => $servicio->huella($alcance),
            'alcance' => $alcance,
            'solicitada_por_id' => $operacion->supervisor_id,
            'decidida_por_id' => User::factory()->rol('supervisor')->create()->id,
            'decidida_at' => now(),
        ]);
    }

    /**
     * M5.4: atajo para pruebas anteriores a M5.4 que pasan una orden a revisión. Completa sus actividades
     * vigentes y tareas (o crea una actividad completada si no hay ninguna) y, si el alcance cambió, vuelve a
     * registrar la autorización aprobada. La solicitud de recepción real se prueba en RecepcionOrdenesTest.
     */
    protected function completarTrabajoAutorizado(Operacion $operacion): void
    {
        $operacion = $operacion->fresh();
        $vigentes = $operacion->actividades()->where('estado', '!=', EstadoActividad::Cancelada->value);
        if (! $vigentes->exists()) {
            Actividad::factory()->en($operacion, User::factory()->create())->create(['estado' => EstadoActividad::Completada]);
        }
        foreach ($operacion->actividades()->where('estado', '!=', EstadoActividad::Cancelada->value)->get() as $actividad) {
            $actividad->tareas()->where('estado', EstadoTarea::Pendiente->value)->update(['estado' => EstadoTarea::Completada->value]);
            $actividad->forceFill(['estado' => EstadoActividad::Completada])->save();
        }
        if (app(AutorizacionOrden::class)->impedimentoParaContinuar($operacion->fresh()) !== null) {
            $this->autorizarAlcanceVigente($operacion);
        }
    }
}
