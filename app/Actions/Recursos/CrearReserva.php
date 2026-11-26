<?php

namespace App\Actions\Recursos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoReserva;
use App\Models\Actividad;
use App\Models\Operacion;
use App\Models\Recurso;
use App\Models\Reserva;
use App\Models\User;
use App\Queries\Recursos\OcupacionRecurso;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Reserva un recurso para una operación (y opcionalmente una actividad suya) en [inicio, fin).
 * Todo se decide dentro de la transacción con las filas bloqueadas en orden fijo
 * (operación → actividad → recurso → reservas), sin confiar en la validación previa del formulario.
 */
class CrearReserva
{
    /** Estados de la operación que admiten reservas nuevas. */
    public const ESTADOS_OPERACION = [EstadoOperacion::Borrador, EstadoOperacion::Planificada, EstadoOperacion::EnEjecucion];

    public function __construct(
        private RegistrarAuditoria $auditoria,
        private OcupacionRecurso $ocupacion,
    ) {}

    /** @param  array{operacion_id: int, actividad_id: ?int, cantidad: int, inicio: CarbonImmutable, fin: CarbonImmutable}  $datos  instantes en UTC */
    public function ejecutar(User $actor, int $recursoId, array $datos): Reserva
    {
        return DB::transaction(function () use ($actor, $recursoId, $datos) {
            $operacion = Operacion::query()->lockForUpdate()->find($datos['operacion_id']);
            $actividad = $datos['actividad_id'] ? Actividad::query()->lockForUpdate()->find($datos['actividad_id']) : null;
            $recurso = Recurso::query()->lockForUpdate()->findOrFail($recursoId);
            Gate::forUser($actor)->authorize('reservar', $recurso);

            $this->validarVinculos($recurso, $operacion, $actividad, $datos['actividad_id']);
            // M5.2: una orden con proceso solo admite reservas de quien tiene asignado ese proceso (mismo mensaje: sin revelar la orden).
            if (! $operacion->procesoAlAlcance($actor)) {
                throw ValidationException::withMessages(['operacion_id' => 'Selecciona una operación del área custodio del recurso.']);
            }
            $this->validarPeriodo($operacion, $actividad, $datos['inicio'], $datos['fin']);
            $this->validarCapacidad($recurso, $datos['cantidad'], $datos['inicio'], $datos['fin']);

            $reserva = (new Reserva)->forceFill([
                'recurso_id' => $recurso->id,
                'operacion_id' => $operacion->id,
                'actividad_id' => $actividad?->id,
                'cantidad' => $datos['cantidad'],
                'inicio' => $datos['inicio'],
                'fin' => $datos['fin'],
                'estado' => EstadoReserva::Reservada,
                'creado_por_id' => $actor->id,
            ]);
            $reserva->save();
            $reserva->forceFill(['codigo' => sprintf('RES-%d-%05d', now(Operacion::ZONA)->year, $reserva->id)])->save();

            $this->auditoria->registrarRecurso('recurso.reserva_creada', $recurso, $actor, ['reserva'], [
                'reserva_id' => ['antes' => null, 'despues' => $reserva->id],
                'reserva_estado' => ['antes' => null, 'despues' => EstadoReserva::Reservada->value],
                'operacion_id' => ['antes' => null, 'despues' => $operacion->id],
                'actividad_id' => ['antes' => null, 'despues' => $actividad?->id],
                'cantidad' => ['antes' => null, 'despues' => $reserva->cantidad],
                'inicio' => ['antes' => null, 'despues' => $reserva->inicio->toIso8601String()],
                'fin' => ['antes' => null, 'despues' => $reserva->fin->toIso8601String()],
            ]);

            return $reserva->setRelation('recurso', $recurso);
        });
    }

    private function validarVinculos(Recurso $recurso, ?Operacion $operacion, ?Actividad $actividad, ?int $actividadId): void
    {
        if (! $recurso->estado->habilitado()) {
            throw ValidationException::withMessages(['recurso' => "El recurso está «{$recurso->estado->etiqueta()}» y no admite reservas."]);
        }
        // M9.1: el activo M3 vinculado debe estar habilitado y operativo. Lectura sin bloqueo: bloquear el activo
        // aquí (después de la operación y el recurso) invertiría el orden de GuardarActivo (activo → órdenes).
        if ($impedimento = $recurso->impedimentoTecnico()) {
            throw ValidationException::withMessages(['recurso' => $impedimento]);
        }
        // Sin préstamos entre áreas: la operación debe ser del área custodio del recurso.
        if ($operacion === null || (int) $operacion->area_id !== (int) $recurso->area_id) {
            throw ValidationException::withMessages(['operacion_id' => 'Selecciona una operación del área custodio del recurso.']);
        }
        if (! in_array($operacion->estado, self::ESTADOS_OPERACION, true)) {
            throw ValidationException::withMessages(['operacion_id' => "La operación {$operacion->codigo} está «{$operacion->estado->etiqueta()}» y no admite reservas nuevas."]);
        }
        if ($actividadId !== null && ($actividad === null || (int) $actividad->operacion_id !== (int) $operacion->id)) {
            throw ValidationException::withMessages(['actividad_id' => 'La actividad debe pertenecer a la operación seleccionada.']);
        }
        if ($actividad !== null && $actividad->estado->terminal()) {
            throw ValidationException::withMessages(['actividad_id' => "La actividad {$actividad->codigo} está «{$actividad->estado->etiqueta()}» y no admite reservas."]);
        }
    }

    private function validarPeriodo(Operacion $operacion, ?Actividad $actividad, CarbonImmutable $inicio, CarbonImmutable $fin): void
    {
        if (! $inicio->lt($fin)) {
            throw ValidationException::withMessages(['fin' => 'El fin debe ser posterior al inicio.']);
        }
        if ($fin->lte(now())) {
            throw ValidationException::withMessages(['fin' => 'El período ya terminó: no se reservan períodos pasados.']);
        }
        if ($inicio->lt(now(Operacion::ZONA)->startOfDay()->utc())) {
            throw ValidationException::withMessages(['inicio' => 'El inicio no puede ser anterior al día de hoy.']);
        }

        [$desde, $hasta] = Reserva::limitesDeFechas($operacion->fecha_inicio->format('Y-m-d'), $operacion->fecha_limite->format('Y-m-d'));
        if ($inicio->lt($desde) || $fin->gt($hasta)) {
            throw ValidationException::withMessages(['inicio' => 'El período debe quedar dentro de la operación ('
                .$operacion->fecha_inicio->format('d/m/Y').' – '.$operacion->fecha_limite->format('d/m/Y').').']);
        }
        if ($actividad !== null) {
            [$desde, $hasta] = Reserva::limitesDeFechas($actividad->fecha_inicio->format('Y-m-d'), $actividad->fecha_limite->format('Y-m-d'));
            if ($inicio->lt($desde) || $fin->gt($hasta)) {
                throw ValidationException::withMessages(['inicio' => 'El período debe quedar dentro de la actividad '.$actividad->codigo.' ('
                    .$actividad->fecha_inicio->format('d/m/Y').' – '.$actividad->fecha_limite->format('d/m/Y').').']);
            }
        }
    }

    private function validarCapacidad(Recurso $recurso, int $cantidad, CarbonImmutable $inicio, CarbonImmutable $fin): void
    {
        if ($cantidad < 1) {
            throw ValidationException::withMessages(['cantidad' => 'La cantidad debe ser al menos 1.']);
        }
        if ($recurso->esIndividual() && $cantidad !== 1) {
            throw ValidationException::withMessages(['cantidad' => 'Un recurso individual se reserva por unidad (cantidad 1).']);
        }
        if ($cantidad > $recurso->cantidad_total) {
            throw ValidationException::withMessages(['cantidad' => 'La cantidad supera la existencia total del recurso ('.$recurso->formatearCantidad($recurso->cantidad_total).').']);
        }

        $vigentes = $this->ocupacion->vigentes($recurso->id, $inicio, $fin, bloquear: true);
        $ocupada = $this->ocupacion->maxima($vigentes, $inicio, $fin);
        if ($ocupada + $cantidad > $recurso->cantidad_total) {
            throw ValidationException::withMessages(['cantidad' => self::mensajeConflicto($recurso, $ocupada, $this->ocupacion->conflictos($vigentes, $inicio, $fin))]);
        }
    }

    public static function mensajeConflicto(Recurso $recurso, int $ocupada, $conflictos): string
    {
        $disponible = max(0, $recurso->cantidad_total - $ocupada);
        $detalle = $conflictos->take(5)->map(fn (Reserva $r) => $r->codigo.' ('.$r->periodoLocal().', '.$recurso->formatearCantidad($r->cantidad).', '
            .($r->usoVencido() ? 'uso vencido sin liberar' : $r->estado->etiqueta()).')')->implode('; ');

        return ($recurso->esIndividual()
            ? 'El recurso ya está reservado en ese período.'
            : 'No hay disponibilidad suficiente en ese período: quedan '.$recurso->formatearCantidad($disponible).' de '.$recurso->formatearCantidad($recurso->cantidad_total).'.')
            .($detalle !== '' ? ' Conflicto con: '.$detalle.'.' : '');
    }
}
