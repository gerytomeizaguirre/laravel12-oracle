<?php

namespace App\Actions\Operaciones;

use App\Actions\Actividades\CancelarActividadesDeOperacion;
use App\Actions\Presupuestos\CompromisosDeOperacion;
use App\Actions\Presupuestos\RevocarDesignacionesEconomicas;
use App\Actions\Recursos\CancelarReservasPendientes;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Contracts\Proyectos\ControlPreparacionProyecto;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoRecepcion;
use App\Models\Operacion;
use App\Models\RecepcionOrden;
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
        private CompromisosDeOperacion $compromisos,
        private AutorizacionOrden $autorizacion,
        private SolicitarRecepcion $recepcion,
        private ControlPreparacionProyecto $preparacionProyecto,
    ) {}

    /** M9.4: true si la última ejecución no cambió nada (cancelación repetida de una orden ya cancelada). */
    public bool $sinCambios = false;

    public function ejecutar(User $actor, Operacion $operacion, EstadoOperacion $destino, ?string $motivo = null): Operacion
    {
        $this->sinCambios = false;

        return DB::transaction(function () use ($actor, $operacion, $destino, $motivo) {
            $operacion = Operacion::query()->lockForUpdate()->findOrFail($operacion->getKey());
            // M9.4: una cancelación repetida (doble envío, carrera) es idempotente para quien gestiona la orden: no crea
            // otra transición, no reaudita ni cambia motivos o reservas.
            if ($destino === EstadoOperacion::Cancelada && $operacion->estado === EstadoOperacion::Cancelada) {
                Gate::forUser($actor)->authorize('confirmarCancelacion', $operacion);
                $this->sinCambios = true;

                return $operacion;
            }
            // Reautorizar sobre la fila bloqueada: el estado o el área pudieron cambiar desde la petición.
            Gate::forUser($actor)->authorize('cambiarEstado', $operacion);
            $origen = $operacion->estado;

            if (! $origen->puedePasarA($destino)) {
                throw ValidationException::withMessages([
                    'estado' => "No se puede pasar de «{$origen->etiqueta()}» a «{$destino->etiqueta()}». Actualiza la página: la operación pudo cambiar.",
                ]);
            }

            // M5.4: «en ejecución → en revisión» es la solicitud de recepción técnica; no existe otra vía que la eluda.
            if ($destino === EstadoOperacion::EnRevision) {
                try {
                    $this->recepcion->ejecutar($actor, $operacion, null);
                } catch (ValidationException $error) {
                    throw ValidationException::withMessages(['estado' => collect($error->errors())->flatten()->first()]);
                }

                return $operacion->refresh();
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
            // M8.1: la orden central de un proyecto externo o mixto no inicia sin contratos ni ejecutores acreditados (M8.2/M8.3).
            if ($impedimento === null && $origen === EstadoOperacion::Planificada && $destino === EstadoOperacion::EnEjecucion) {
                $impedimento = $this->preparacionProyecto->impedimentoParaIniciar($operacion);
            }
            // Fase 2: un proyecto mixto no se planifica sin la justificación de la ejecución mixta.
            if ($impedimento === null && $origen === EstadoOperacion::Borrador && $destino === EstadoOperacion::Planificada) {
                $impedimento = $this->preparacionProyecto->impedimentoParaPlanificar($operacion);
            }
            if ($impedimento !== null) {
                throw ValidationException::withMessages(['estado' => $impedimento]);
            }

            if ($destino === EstadoOperacion::Finalizada) {
                $this->cierre->verificar($operacion);
            }
            // M5.4: devolver a ejecución o cancelar con una recepción pendiente la anula sin decisión de revisor.
            if ($origen === EstadoOperacion::EnRevision && $destino !== EstadoOperacion::Finalizada) {
                $this->anularRecepcionPendiente($actor, $operacion, (string) $motivo);
            }
            $reservasPorCancelar = null;
            $compromisosPropuestos = [];
            if ($destino === EstadoOperacion::Cancelada) {
                // RF-077 (M9.4). Orden de bloqueo fijo: operación → actividades → activos M3 → recursos → reservas.
                $operacion->actividades()->noTerminales()->orderBy('id')->lockForUpdate()->pluck('id');
                // Rechaza todo si queda algo entregado sin devolver (de cualquier actividad o de la orden).
                $reservasPorCancelar = $this->reservas->verificarOperacion($actor, $operacion);
                // M10.2: después de las reservas, presupuesto → compromisos. Rechaza todo si hay compromisos activos.
                $compromisosPropuestos = $this->compromisos->verificarCancelacion($operacion);
                // Sus actividades pendientes o en ejecución (y tareas pendientes) se cancelan con ella.
                $this->actividades->ejecutar($actor, $operacion);
            }

            $operacion->forceFill([
                'estado' => $destino,
                'fecha_cierre' => $destino === EstadoOperacion::Finalizada ? now() : $operacion->fecha_cierre,
            ])->save();

            $transicion = $operacion->transiciones()->forceCreate([
                'estado_anterior' => $origen,
                'estado_nuevo' => $destino,
                'motivo' => $motivo,
                'user_id' => $actor->id,
            ]);

            if ($reservasPorCancelar !== null) {
                // Reservas no entregadas: motivo fijo ligado a la decisión de la orden y a su transición.
                $this->reservas->cancelar($actor, $reservasPorCancelar, "Cancelada junto con la operación {$operacion->codigo}.",
                    ['origen' => 'operacion', 'transicion_id' => (int) $transicion->id]);
                $this->compromisos->cancelarPropuestos($actor, $operacion, $compromisosPropuestos);
            }

            $this->auditoria->registrarOperacion('operacion.estado_cambiado', $operacion, $actor, ['estado'], [
                'estado' => ['antes' => $origen->value, 'despues' => $destino->value],
            ]);
            // D11 (causa 5): las designaciones vinculadas a una orden terminal se revocan en la misma transacción.
            if ($destino->terminal()) {
                app(RevocarDesignacionesEconomicas::class)->porOrdenTerminal($actor, $operacion);
            }

            return $operacion;
        });
    }

    private function anularRecepcionPendiente(User $actor, Operacion $operacion, string $motivo): void
    {
        $pendiente = $operacion->recepciones()->where('estado', EstadoRecepcion::Pendiente->value)->lockForUpdate()->first();
        if ($pendiente === null) {
            return;
        }
        $afectadas = RecepcionOrden::query()->whereKey($pendiente->id)->where('estado', EstadoRecepcion::Pendiente->value)->whereNull('decidida_por_id')
            ->toBase()->update(['estado' => EstadoRecepcion::Anulada->value, 'motivo_decision' => $motivo, 'updated_at' => now()]);
        if ($afectadas !== 1) {
            throw ValidationException::withMessages(['estado' => DecidirRecepcion::CONFLICTO]);
        }
        $this->auditoria->registrarOperacion('operacion.recepcion_anulada', $operacion, $actor, ['recepcion'], [
            'recepcion_id' => $pendiente->id,
            'recepcion_numero' => $pendiente->numero,
            'recepcion_estado' => ['antes' => EstadoRecepcion::Pendiente->value, 'despues' => EstadoRecepcion::Anulada->value],
        ]);
    }
}
