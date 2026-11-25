<?php

namespace Tests\Feature\Operaciones;

use App\Enums\EstadoSolicitudAutorizacion;
use App\Enums\TipoAutorizacion;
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
}
