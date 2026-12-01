<?php

namespace App\Actions\Recursos;

use App\Actions\Notificaciones\NotificarEvento;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoReserva;
use App\Models\Actividad;
use App\Models\Activo;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Recurso;
use App\Models\Reserva;
use App\Models\Subarea;
use App\Models\User;
use App\Queries\Recursos\OcupacionRecurso;
use App\Support\Concurrencia\TransaccionAcotada;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Reserva un recurso para una operación (y opcionalmente una actividad suya) en [inicio, fin).
 * Todo se decide dentro de la transacción con las filas bloqueadas en orden fijo, sin confiar en la
 * validación previa del formulario ni en la consulta de disponibilidad:
 *
 *   operación → actividad → activo M3 vinculado → recurso → reservas vigentes
 *
 * M9.2: la operación va antes que el activo porque M5/M6 bloquean operación → activo (ResolverContextoOperacion,
 * GuardarIntervencion); el activo va antes que el recurso como en ActualizarRecurso y GuardarActivo. El vínculo
 * recurso → activo se lee sin bloqueo y se revalida con el recurso ya bloqueado.
 *
 * Idempotencia: token UUID del formulario (único en base) + huella del contenido. Un reintento del mismo actor
 * con el mismo contenido devuelve la reserva ya creada (wasRecentlyCreated = false); cualquier otro uso del
 * token se rechaza sin revelar la reserva.
 */
class CrearReserva
{
    /** Estados de la operación que admiten reservas nuevas. */
    public const ESTADOS_OPERACION = [EstadoOperacion::Borrador, EstadoOperacion::Planificada, EstadoOperacion::EnEjecucion];

    public function __construct(
        private RegistrarAuditoria $auditoria,
        private OcupacionRecurso $ocupacion,
        private NotificarEvento $notificar,
    ) {}

    /** @param  array{operacion_id: int, actividad_id: ?int, cantidad: int, inicio: CarbonImmutable, fin: CarbonImmutable, token_envio?: string, version_recurso?: int}  $datos  instantes en UTC */
    public function ejecutar(User $actor, int $recursoId, array $datos): Reserva
    {
        $token = (string) ($datos['token_envio'] ?? Str::uuid());
        if (! Str::isUuid($token)) {
            throw ValidationException::withMessages(['token_envio' => 'El formulario de reserva no es válido. Actualiza la página.']);
        }
        // Minúsculas: la unicidad no debe depender de la intercalación del motor (MySQL ignora mayúsculas; SQLite no).
        $token = strtolower($token);
        $actividadId = isset($datos['actividad_id']) ? (int) $datos['actividad_id'] : null;
        $datos['actividad_id'] = $actividadId;
        $huella = self::huella($recursoId, (int) $datos['operacion_id'], $actividadId, (int) $datos['cantidad'], $datos['inicio'], $datos['fin']);

        try {
            // E2.3B.2: tres intentos totales solo ante interbloqueo 1213; una espera agotada 1205 no se repite y la espera
            // de la sesión queda acotada mientras dura el alta. Dentro de otra transacción, el error llega a su propietario.
            return TransaccionAcotada::ejecutar(function () use ($actor, $recursoId, $datos, $actividadId, $token, $huella) {
                $operacion = Operacion::query()->lockForUpdate()->find($datos['operacion_id']);
                $actividad = $actividadId ? Actividad::query()->lockForUpdate()->find($actividadId) : null;
                $recurso = self::bloquearRecursoConActivo($recursoId, 'recurso');
                Gate::forUser($actor)->authorize('reservar', $recurso);

                $this->validarVinculos($recurso, $operacion, $actividad, $datos['actividad_id']);
                // M5.2: una orden con proceso solo admite reservas de quien tiene asignado ese proceso (mismo mensaje: sin revelar la orden).
                if (! $operacion->procesoAlAlcance($actor)) {
                    throw ValidationException::withMessages(['operacion_id' => 'Selecciona una operación del área custodio del recurso.']);
                }
                $existente = self::porToken($token);
                if ($existente !== null) {
                    if ((int) $existente->creado_por_id !== (int) $actor->id || (int) $existente->recurso_id !== $recursoId
                        || ! hash_equals((string) $existente->huella_envio, $huella)) {
                        throw ValidationException::withMessages(['token_envio' => 'Este formulario ya fue utilizado con otros datos. Actualiza la página.']);
                    }

                    return $existente->setRelation('recurso', $recurso);
                }
                if (isset($datos['version_recurso']) && (int) $datos['version_recurso'] !== (int) $recurso->version) {
                    throw ValidationException::withMessages(['version_recurso' => 'El recurso cambió desde que abriste el formulario. Actualiza la página.']);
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
                    'token_envio' => $token,
                    'huella_envio' => $huella,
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
                // M11.2: si otra persona reserva para una actividad, se avisa a su responsable.
                if ($actividad !== null) {
                    $this->notificar->despuesDelCommit('reserva.registrada', 'actividad', $actividad->id, 'reserva-'.$reserva->id, [$actividad->responsable_id], $actor,
                        "Reserva {$reserva->codigo} para tu actividad {$actividad->codigo}", mb_substr($recurso->nombre, 0, 100).' · '.$reserva->periodoLocal());
                }

                return $reserva->setRelation('recurso', $recurso);
            }, (int) config('recursos.reservas.intentos_interbloqueo'), (int) config('recursos.reservas.espera_bloqueo_segundos'));
        } catch (UniqueConstraintViolationException) {
            // La restricción única decide carreras entre conexiones; el reintento solo devuelve datos propios.
            $existente = Reserva::query()->where('token_envio', $token)->first();
            $recurso = Recurso::query()->findOrFail($recursoId);
            Gate::forUser($actor)->authorize('reservar', $recurso);
            if ($existente !== null && (int) $existente->creado_por_id === (int) $actor->id
                && (int) $existente->recurso_id === $recursoId && hash_equals((string) $existente->huella_envio, $huella)) {
                return $existente->setRelation('recurso', $recurso);
            }
            throw ValidationException::withMessages(['token_envio' => 'Este formulario ya fue utilizado. Actualiza la página.']);
        }
    }

    /**
     * Bloquea activo M3 vinculado → recurso. El vínculo se lee sin bloqueo (bloquear el recurso antes que el
     * activo invertiría el orden de ActualizarRecurso/GuardarActivo) y se comprueba de nuevo con el recurso
     * bloqueado: si otra transacción lo cambió entre ambas lecturas, se rechaza sin reintentar.
     */
    public static function bloquearRecursoConActivo(int $recursoId, string $campoError): Recurso
    {
        $activoPrevio = Recurso::query()->whereKey($recursoId)->value('activo_id');
        $activoPrevio = $activoPrevio === null ? null : (int) $activoPrevio;
        $activo = $activoPrevio === null ? null : Activo::query()->lockForUpdate()->find($activoPrevio);
        $recurso = Recurso::query()->lockForUpdate()->findOrFail($recursoId);
        if (($recurso->activo_id === null ? null : (int) $recurso->activo_id) !== $activoPrevio) {
            throw ValidationException::withMessages([$campoError => 'El activo M3 vinculado al recurso cambió mientras se procesaba la solicitud. Actualiza la página y vuelve a intentarlo.']);
        }

        // Un vínculo roto (activo inexistente) lo trata impedimentoTecnico() como no disponible.
        return $activoPrevio === null ? $recurso : $recurso->setRelation('activo', $activo);
    }

    /**
     * E2.3A: reserva previa del token, sin FOR UPDATE sobre un token inexistente. En InnoDB esa lectura bloqueaba el
     * hueco del índice único y dos reservas independientes se interbloqueaban al insertar. La instantánea de REPEATABLE
     * READ nace en la primera lectura simple de la transacción, posterior al bloqueo de la operación (que serializa los
     * reenvíos del mismo formulario): ve todo lo confirmado antes de obtenerlo. Cualquier otra carrera la decide el
     * índice UNIQUE (catch de ejecutar(), con lectura nueva fuera de la transacción revertida). Si la fila existe, se
     * bloquea solo ese registro por su clave primaria, como antes.
     */
    private static function porToken(string $token): ?Reserva
    {
        $previa = Reserva::query()->where('token_envio', $token)->first();

        return $previa === null ? null : Reserva::query()->lockForUpdate()->find($previa->id);
    }

    /** Huella del contenido de la solicitud: el mismo token solo vale para exactamente los mismos datos. */
    public static function huella(int $recursoId, int $operacionId, ?int $actividadId, int $cantidad, CarbonImmutable $inicio, CarbonImmutable $fin): string
    {
        return hash('sha256', json_encode([$recursoId, $operacionId, $actividadId, $cantidad,
            $inicio->utc()->format('Y-m-d H:i:s'), $fin->utc()->format('Y-m-d H:i:s')]));
    }

    private function validarVinculos(Recurso $recurso, ?Operacion $operacion, ?Actividad $actividad, ?int $actividadId): void
    {
        if (! $recurso->estado->habilitado()) {
            throw ValidationException::withMessages(['recurso' => "El recurso está «{$recurso->estado->etiqueta()}» y no admite reservas."]);
        }
        // El activo M3 está bloqueado (bloquearRecursoConActivo): un cambio técnico concurrente espera o ya es visible.
        if ($impedimento = $recurso->impedimentoTecnico()) {
            throw ValidationException::withMessages(['recurso' => $impedimento]);
        }
        // Sin préstamos entre áreas: la operación debe ser del área custodio del recurso.
        if ($operacion === null || (int) $operacion->area_id !== (int) $recurso->area_id) {
            throw ValidationException::withMessages(['operacion_id' => 'Selecciona una operación del área custodio del recurso.']);
        }
        // D-12: un recurso adscrito a un proceso no puede pasar a otro proceso mediante
        // la reserva ordinaria. El préstamo exige una decisión independiente aún no habilitada.
        if ($recurso->proceso_id !== null && (int) $recurso->proceso_id !== (int) $operacion->proceso_id) {
            throw ValidationException::withMessages(['operacion_id' => 'El préstamo entre procesos requiere aprobación independiente. La reserva ordinaria no lo autoriza.']);
        }
        if (! $operacion->area()->where('activo', true)->exists()
            || ($operacion->proceso_id !== null && ! Proceso::query()->whereKey($operacion->proceso_id)
                ->lockForUpdate()->where('activo', true)->exists())
            || ($operacion->subarea_id !== null && ! Subarea::query()->whereKey($operacion->subarea_id)
                ->lockForUpdate()->where('activo', true)->exists())
            || ($recurso->proceso_id !== null && ! Proceso::query()->whereKey($recurso->proceso_id)
                ->lockForUpdate()->where('activo', true)->exists())
            || ($recurso->subarea_id !== null && ! Subarea::query()->whereKey($recurso->subarea_id)
                ->lockForUpdate()->where('activo', true)->exists())) {
            throw ValidationException::withMessages(['operacion_id' => 'La estructura de la orden o del recurso está inactiva y no admite reservas nuevas.']);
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
