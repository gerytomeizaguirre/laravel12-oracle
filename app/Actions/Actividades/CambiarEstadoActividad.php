<?php

namespace App\Actions\Actividades;

use App\Actions\Recursos\CancelarReservasPendientes;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoTarea;
use App\Models\Actividad;
use App\Models\User;
use App\Queries\Operaciones\AutorizacionOrden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class CambiarEstadoActividad
{
    public function __construct(
        private RegistrarAuditoria $auditoria,
        private BloquearActividad $bloquear,
        private CancelarReservasPendientes $reservas,
        private AutorizacionOrden $autorizacion,
    ) {}

    /** M9.4: true si la última ejecución no cambió nada (cancelación repetida). */
    public bool $sinCambios = false;

    public function ejecutar(User $actor, Actividad $actividad, EstadoActividad $destino, ?string $motivo = null): Actividad
    {
        $this->sinCambios = false;

        return DB::transaction(function () use ($actor, $actividad, $destino, $motivo) {
            $actividad = ($this->bloquear)($actividad);
            Gate::forUser($actor)->authorize('view', $actividad);
            $origen = $actividad->estado;

            // M9.4: cancelar una actividad ya cancelada es idempotente para quien gestiona su orden (sin escrituras).
            if ($destino === EstadoActividad::Cancelada && $origen === EstadoActividad::Cancelada) {
                Gate::forUser($actor)->authorize('confirmarCancelacion', $actividad);
                $this->sinCambios = true;

                return $actividad;
            }

            if (! $origen->puedePasarA($destino)) {
                throw ValidationException::withMessages([
                    'estado' => "No se puede pasar de «{$origen->etiqueta()}» a «{$destino->etiqueta()}». Actualiza la página: la actividad pudo cambiar.",
                ]);
            }
            // Reautorizar sobre las filas bloqueadas, con la facultad que corresponde a cada transición.
            Gate::forUser($actor)->authorize(match ($destino) {
                EstadoActividad::EnEjecucion => 'iniciar',
                EstadoActividad::Completada => 'completar',
                default => 'cancelar',
            }, $actividad);

            $impedimentos = match ($destino) {
                EstadoActividad::EnEjecucion => $this->impedimentosParaIniciar($actividad),
                EstadoActividad::Completada => $this->impedimentosParaCompletar($actividad),
                default => [],
            };
            if ($impedimentos !== []) {
                throw ValidationException::withMessages(['estado' => 'No se puede '.mb_strtolower($origen->accionHacia($destino)).': '.implode(' ', $impedimentos)]);
            }

            if ($destino === EstadoActividad::Cancelada) {
                $motivo = trim((string) $motivo);
                if (mb_strlen($motivo) < 5) {
                    throw ValidationException::withMessages(['motivo' => 'Indica el motivo de la cancelación (al menos 5 caracteres).']);
                }
                // RF-077 (M9.4): rechaza si algo de esta actividad sigue entregado sin devolver y, tras la transición,
                // cancela solo sus reservas no entregadas con motivo fijo. Bloqueos: operación → actividad (ya
                // bloqueadas) → activos M3 → recursos → reservas.
                $porCancelar = $this->reservas->verificarActividad($actor, $actividad);
                $transicion = $this->cancelar($actor, $actividad, $motivo, 'Cancelada junto con su actividad.');
                $this->reservas->cancelar($actor, $porCancelar, "Cancelada junto con la actividad {$actividad->codigo}.",
                    ['origen' => 'actividad', 'transicion_id' => (int) $transicion->id]);

                return $actividad;
            }

            $actividad->forceFill([
                'estado' => $destino,
                'fecha_completada' => $destino === EstadoActividad::Completada ? now() : null,
            ])->save();
            $this->registrar($actor, $actividad, $origen, null);

            return $actividad;
        });
    }

    /** @return list<string> */
    public function impedimentosParaIniciar(Actividad $actividad): array
    {
        if ($actividad->operacion->estado !== EstadoOperacion::EnEjecucion) {
            return ['la operación debe estar en ejecución (ahora está «'.$actividad->operacion->estado->etiqueta().'»).'];
        }
        // M5.3: sin autorización vigente la orden no admite continuar el trabajo.
        $impedimento = $this->autorizacion->impedimentoParaContinuar($actividad->operacion, null);

        return $impedimento === null ? [] : [$impedimento];
    }

    /**
     * Completar exige operación en ejecución, ninguna tarea pendiente y avance del 100 %.
     *
     * @return list<string>
     */
    public function impedimentosParaCompletar(Actividad $actividad): array
    {
        $pendientes = $actividad->tareas()->where('estado', EstadoTarea::Pendiente->value)->count();
        $avance = $actividad->avance();

        // M5.4 (RF-043): si la versión del catálogo exige evidencia, debe registrarse antes de completar (una actividad
        // completada ya no admite evidencias).
        $version = $actividad->versionCatalogo()->first(['id', 'evidencia_requerida', 'evidencia_detalle']);
        $faltaEvidencia = $version?->evidencia_requerida === true && ! $actividad->evidencias()->exists();

        return array_values(array_filter([
            $this->impedimentosParaIniciar($actividad)[0] ?? null,
            $pendientes > 0 ? "tiene $pendientes ".($pendientes === 1 ? 'tarea pendiente' : 'tareas pendientes').'.' : null,
            $pendientes === 0 && $avance < 100 ? "el avance es $avance % y debe ser 100 %." : null,
            $faltaEvidencia ? 'el catálogo exige registrar evidencia'.($version->evidencia_detalle ? " ({$version->evidencia_detalle})" : '').' y todavía no hay ninguna.' : null,
        ]));
    }

    /**
     * Cancela la actividad y sus tareas pendientes conservando la historia. Uso interno: quien llama
     * ya autorizó la acción y bloqueó la operación y la actividad dentro de la transacción.
     */
    public function cancelar(User $actor, Actividad $actividad, string $motivo, string $motivoTareas): Model
    {
        $origen = $actividad->estado;
        $tareas = $actividad->tareas()->where('estado', EstadoTarea::Pendiente->value)->lockForUpdate()->pluck('id');
        if ($tareas->isNotEmpty()) {
            $actividad->tareas()->whereKey($tareas)->update([
                'estado' => EstadoTarea::Cancelada->value,
                'motivo_cancelacion' => $motivoTareas,
                'cerrada_por_id' => $actor->id,
                'cerrada_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $actividad->forceFill(['estado' => EstadoActividad::Cancelada])->save();

        return $this->registrar($actor, $actividad, $origen, $motivo, $tareas->count());
    }

    /** @return Model transición registrada */
    private function registrar(User $actor, Actividad $actividad, EstadoActividad $origen, ?string $motivo, int $tareasCanceladas = 0): Model
    {
        $transicion = $actividad->transiciones()->forceCreate([
            'estado_anterior' => $origen,
            'estado_nuevo' => $actividad->estado,
            'motivo' => $motivo,
            'user_id' => $actor->id,
        ]);

        // El motivo queda en la trazabilidad de la actividad, no en la bitácora.
        $valores = ['estado' => ['antes' => $origen->value, 'despues' => $actividad->estado->value]];
        if ($tareasCanceladas > 0) {
            $valores['tareas'] = ['antes' => null, 'despues' => $tareasCanceladas];
        }
        $this->auditoria->registrarActividad('actividad.estado_cambiado', $actividad, $actor, ['estado'], $valores);

        return $transicion;
    }
}
