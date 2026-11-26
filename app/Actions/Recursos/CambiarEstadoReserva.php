<?php

namespace App\Actions\Recursos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoReserva;
use App\Models\Operacion;
use App\Models\Recurso;
use App\Models\Reserva;
use App\Models\User;
use App\Queries\Operaciones\AutorizacionOrden;
use App\Queries\Recursos\OcupacionRecurso;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Entregar (reservada → en uso), liberar (en uso → liberada) y cancelar (reservada → cancelada).
 * Bloquea en el mismo orden que CrearReserva: operación → activo M3 → recurso → reserva.
 */
class CambiarEstadoReserva
{
    public function __construct(
        private RegistrarAuditoria $auditoria,
        private OcupacionRecurso $ocupacion,
        private AutorizacionOrden $autorizacion,
    ) {}

    /**
     * Entrega efectiva: usa la misma reserva (no descuenta capacidad dos veces). Solo dentro del período
     * autorizado [inicio, fin): para adelantar el uso se cancela y se registra otra reserva, con nueva
     * comprobación de capacidad. Exige la operación en ejecución, el recurso disponible y que lo ya
     * entregado —incluidos usos vencidos sin liberar, que siguen ocupando— deje sitio.
     */
    public function activar(User $actor, Reserva $reserva): Reserva
    {
        return DB::transaction(function () use ($actor, $reserva) {
            $reserva = $this->bloquear($reserva);
            $this->autorizar($actor, 'activar', $reserva, EstadoReserva::EnUso);
            $recurso = $reserva->recurso;
            $ahora = CarbonImmutable::now();

            if ($reserva->operacion->estado !== EstadoOperacion::EnEjecucion) {
                throw ValidationException::withMessages(['estado' => "La operación {$reserva->operacion->codigo} debe estar en ejecución para entregar el recurso."]);
            }
            if ($impedimento = $this->autorizacion->impedimentoParaContinuar($reserva->operacion, 'entregar el recurso')) {
                throw ValidationException::withMessages(['estado' => $impedimento]);
            }
            if (! $recurso->estado->habilitado()) {
                throw ValidationException::withMessages(['estado' => "El recurso está «{$recurso->estado->etiqueta()}»: no puede entregarse."]);
            }
            // El activo M3 está bloqueado desde bloquear(); no puede cambiar de estado entre lectura y entrega.
            if ($impedimento = $recurso->impedimentoTecnico()) {
                throw ValidationException::withMessages(['estado' => $impedimento]);
            }
            if ($ahora->lt($reserva->inicio)) {
                throw ValidationException::withMessages(['estado' => "La reserva {$reserva->codigo} empieza el "
                    .$reserva->inicio->timezone(Operacion::ZONA)->format('d/m/Y H:i').': no puede entregarse antes. Para adelantar el uso, cancélala y registra una nueva reserva.']);
            }
            if ($reserva->fin->lte($ahora)) {
                throw ValidationException::withMessages(['estado' => "El período de la reserva {$reserva->codigo} ya terminó: cancélala y registra una nueva."]);
            }

            // Todo con el recurso bloqueado y lecturas bloqueantes (datos actuales, no la instantánea).
            $entregadas = $this->ocupacion->entregadas($recurso->id, bloquear: true);
            $entregada = (int) $entregadas->sum('cantidad');
            if ($entregada + $reserva->cantidad > $recurso->cantidad_total) {
                $vencidos = $entregadas->filter(fn (Reserva $r) => $r->usoVencido($ahora))->sortBy('codigo')->pluck('codigo');
                throw ValidationException::withMessages(['estado' => 'No hay unidades libres para entregar: '.$recurso->formatearCantidad($entregada).' ya están en uso'
                    .($vencidos->isNotEmpty() ? ', incluidos usos vencidos sin liberar ('.$vencidos->implode(', ').'). Libéralos primero' : '').'.']);
            }
            // Desde ahora hasta el fin, junto con las demás reservas vigentes que se cruzan.
            $otras = $this->ocupacion->vigentes($recurso->id, $ahora, $reserva->fin, $reserva->id, bloquear: true);
            $ocupada = $this->ocupacion->maxima($otras, $ahora, $reserva->fin, $ahora);
            if ($ocupada + $reserva->cantidad > $recurso->cantidad_total) {
                throw ValidationException::withMessages(['estado' => CrearReserva::mensajeConflicto($recurso, $ocupada, $this->ocupacion->conflictos($otras, $ahora, $reserva->fin, $ahora))]);
            }

            $reserva->forceFill(['estado' => EstadoReserva::EnUso, 'activada_por_id' => $actor->id, 'activada_at' => $ahora])->save();
            $this->registrar('recurso.reserva_activada', $actor, $reserva, EstadoReserva::Reservada);

            return $reserva;
        });
    }

    /** Devuelve el recurso: deja de ocupar capacidad desde este momento y conserva la historia. */
    public function liberar(User $actor, Reserva $reserva): Reserva
    {
        return DB::transaction(function () use ($actor, $reserva) {
            $reserva = $this->bloquear($reserva);
            $this->autorizar($actor, 'liberar', $reserva, EstadoReserva::Liberada);

            $reserva->forceFill(['estado' => EstadoReserva::Liberada, 'liberada_por_id' => $actor->id, 'liberada_at' => now()])->save();
            $this->registrar('recurso.reserva_liberada', $actor, $reserva, EstadoReserva::EnUso);

            return $reserva;
        });
    }

    /** Cancela una reserva no entregada; el motivo queda en la reserva, nunca en la bitácora. */
    public function cancelar(User $actor, Reserva $reserva, ?string $motivo): Reserva
    {
        return DB::transaction(function () use ($actor, $reserva, $motivo) {
            $reserva = $this->bloquear($reserva);
            $this->autorizar($actor, 'cancelar', $reserva, EstadoReserva::Cancelada);

            $motivo = trim((string) $motivo);
            if (mb_strlen($motivo) < 5) {
                throw ValidationException::withMessages(['motivo' => 'Indica el motivo de la cancelación (al menos 5 caracteres).']);
            }
            $this->marcarCancelada($actor, $reserva, $motivo);

            return $reserva;
        });
    }

    /** Usado también por la cancelación de operaciones (con la operación ya bloqueada). */
    public function marcarCancelada(User $actor, Reserva $reserva, string $motivo): void
    {
        $reserva->forceFill([
            'estado' => EstadoReserva::Cancelada,
            'motivo_cancelacion' => $motivo,
            'cancelada_por_id' => $actor->id,
            'cancelada_at' => now(),
        ])->save();
        $this->registrar('recurso.reserva_cancelada', $actor, $reserva, EstadoReserva::Reservada);
    }

    /** Mismo orden que CrearReserva: operación → activo M3 → recurso → reserva. */
    private function bloquear(Reserva $reserva): Reserva
    {
        $operacion = Operacion::query()->lockForUpdate()->findOrFail($reserva->operacion_id);
        $recurso = CrearReserva::bloquearRecursoConActivo((int) $reserva->recurso_id, 'estado');
        $bloqueada = Reserva::query()->lockForUpdate()->findOrFail($reserva->getKey());

        return $bloqueada->setRelation('operacion', $operacion)->setRelation('recurso', $recurso);
    }

    /** Primero el alcance (403 a quien no gestiona), después la transición (mensaje si cambió el estado). */
    private function autorizar(User $actor, string $habilidad, Reserva $reserva, EstadoReserva $destino): void
    {
        Gate::forUser($actor)->authorize('gestiona', $reserva->recurso);
        if (! $reserva->estado->puedePasarA($destino)) {
            throw ValidationException::withMessages([
                'estado' => "La reserva {$reserva->codigo} está «{$reserva->estado->etiqueta()}» y no puede pasar a «{$destino->etiqueta()}». Actualiza la página.",
            ]);
        }
        Gate::forUser($actor)->authorize($habilidad, $reserva);
    }

    private function registrar(string $accion, User $actor, Reserva $reserva, EstadoReserva $anterior): void
    {
        $this->auditoria->registrarRecurso($accion, $reserva->recurso, $actor, ['reserva'], [
            'reserva_id' => ['antes' => null, 'despues' => $reserva->id],
            'reserva_estado' => ['antes' => $anterior->value, 'despues' => $reserva->estado->value],
            'operacion_id' => ['antes' => null, 'despues' => $reserva->operacion_id],
        ]);
    }
}
