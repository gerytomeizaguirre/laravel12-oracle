<?php

namespace App\Actions\Operaciones;

use App\Actions\Actividades\CancelarActividadesDeOperacion;
use App\Actions\Recursos\CancelarReservasPendientes;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoOperacion;
use App\Models\Operacion;
use App\Models\User;
use App\Queries\Operaciones\AutorizacionOrden;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class CambiarEstadoOperacion
{
    public function __construct(
        private RegistrarAuditoria $auditoria,
        private VerificarCierreOperacion $cierre,
        private CancelarActividadesDeOperacion $actividades,
        private CancelarReservasPendientes $reservas,
        private AutorizacionOrden $autorizacion,
    ) {}

    public function ejecutar(User $actor, Operacion $operacion, EstadoOperacion $destino, ?string $motivo = null): Operacion
    {
        return DB::transaction(function () use ($actor, $operacion, $destino, $motivo) {
            $operacion = Operacion::query()->lockForUpdate()->findOrFail($operacion->getKey());
            // Reautorizar sobre la fila bloqueada: el estado o el área pudieron cambiar desde la petición.
            Gate::forUser($actor)->authorize('cambiarEstado', $operacion);
            $origen = $operacion->estado;

            if (! $origen->puedePasarA($destino)) {
                throw ValidationException::withMessages([
                    'estado' => "No se puede pasar de «{$origen->etiqueta()}» a «{$destino->etiqueta()}». Actualiza la página: la operación pudo cambiar.",
                ]);
            }

            $motivo = $origen->requiereMotivo($destino) ? trim((string) $motivo) : null;
            if ($origen->requiereMotivo($destino) && mb_strlen($motivo) < 5) {
                throw ValidationException::withMessages(['motivo' => 'Indica el motivo del cambio (al menos 5 caracteres).']);
            }

            // M5.3 (RF-041): la autorización se valida aquí, en servidor, aunque se manipule la interfaz.
            $impedimento = match (true) {
                $origen === EstadoOperacion::Planificada && $destino === EstadoOperacion::EnEjecucion => $this->autorizacion->impedimentoParaIniciar($operacion),
                in_array($destino, [EstadoOperacion::EnEjecucion, EstadoOperacion::EnRevision, EstadoOperacion::Finalizada], true) => $this->autorizacion->impedimentoParaContinuar($operacion, mb_strtolower($origen->accionHacia($destino))),
                default => null,
            };
            if ($impedimento !== null) {
                throw ValidationException::withMessages(['estado' => $impedimento]);
            }

            if ($destino === EstadoOperacion::Finalizada) {
                $this->cierre->verificar($operacion);
            }
            if ($destino === EstadoOperacion::Cancelada) {
                // Orden de bloqueo fijo: operación → actividades → recursos → reservas.
                $operacion->actividades()->noTerminales()->orderBy('id')->lockForUpdate()->pluck('id');
                // M5: exige liberar los recursos en uso y cancela las reservas no entregadas (de todas sus actividades).
                $this->reservas->deOperacion($actor, $operacion);
                // Sus actividades pendientes o en ejecución (y tareas pendientes) se cancelan con ella.
                $this->actividades->ejecutar($actor, $operacion);
            }

            $operacion->forceFill([
                'estado' => $destino,
                'fecha_cierre' => $destino === EstadoOperacion::Finalizada ? now() : $operacion->fecha_cierre,
            ])->save();

            $operacion->transiciones()->forceCreate([
                'estado_anterior' => $origen,
                'estado_nuevo' => $destino,
                'motivo' => $motivo,
                'user_id' => $actor->id,
            ]);

            $this->auditoria->registrarOperacion('operacion.estado_cambiado', $operacion, $actor, ['estado'], [
                'estado' => ['antes' => $origen->value, 'despues' => $destino->value],
            ]);

            return $operacion;
        });
    }
}
