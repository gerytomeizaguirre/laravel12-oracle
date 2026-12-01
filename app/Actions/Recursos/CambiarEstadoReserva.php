<?php

namespace App\Actions\Recursos;

use App\Actions\Notificaciones\NotificarEvento;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoReserva;
use App\Enums\TipoMovimientoReserva;
use App\Models\Actividad;
use App\Models\MovimientoReserva;
use App\Models\Operacion;
use App\Models\Reserva;
use App\Models\User;
use App\Queries\Operaciones\AutorizacionOrden;
use App\Queries\Recursos\OcupacionRecurso;
use App\Queries\Recursos\ResponsablesReserva;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Ciclo físico de una reserva sobre los cuatro estados heredados:
 *
 * - Entregar: reservada → en uso. Una sola entrega por reserva, de toda la cantidad reservada, a un receptor
 *   autorizado (ResponsablesReserva), dentro de [inicio, fin) y con la hora del servidor.
 * - Devolver (M9.3): registra unidades devueltas; parcial mientras quede algo pendiente (sigue en uso) y
 *   liberada cuando se devuelve todo. Puede hacerse después del fin del período. Nunca crea otra entrega.
 * - Liberar: devolución total de lo pendiente (compatibilidad con el flujo heredado).
 * - Cancelar: reservada → cancelada con motivo.
 *
 * Bloqueos, como CrearReserva: operación → actividad → activo M3 → recurso → reserva → movimientos.
 * Cada entrega y devolución deja un MovimientoReserva con token idempotente (no se guarda en la bitácora).
 */
class CambiarEstadoReserva
{
    public function __construct(
        private RegistrarAuditoria $auditoria,
        private OcupacionRecurso $ocupacion,
        private AutorizacionOrden $autorizacion,
        private ResponsablesReserva $responsables,
        private NotificarEvento $notificar,
    ) {}

    /**
     * Entrega efectiva: usa la misma reserva (no descuenta capacidad dos veces). Solo dentro del período
     * autorizado [inicio, fin): para adelantar el uso se cancela y se registra otra reserva. Exige la
     * operación en ejecución y autorizada, el recurso disponible, el activo M3 operativo, la actividad
     * abierta y que lo ya entregado —incluidos usos vencidos sin devolver— deje sitio.
     *
     * @param  array{receptor_id?: int|string|null, observaciones?: ?string, token_envio?: ?string}  $datos
     */
    public function activar(User $actor, Reserva $reserva, array $datos = []): MovimientoReserva
    {
        $token = $this->token($datos);
        $receptorId = isset($datos['receptor_id']) && ctype_digit((string) $datos['receptor_id']) ? (int) $datos['receptor_id'] : null;
        $observaciones = $this->observaciones($datos);
        $huella = hash('sha256', json_encode([(int) $reserva->getKey(), 'entrega', $receptorId, $observaciones]));

        return $this->idempotente($actor, $reserva, $token, $huella, function () use ($actor, $reserva, $token, $huella, $receptorId, $observaciones) {
            $reserva = $this->bloquear($reserva);
            if ($existente = $this->movimientoPrevio($actor, $reserva, $token, $huella)) {
                return $existente;
            }
            $this->autorizar($actor, 'activar', $reserva, EstadoReserva::EnUso);
            $recurso = $reserva->recurso;
            $ahora = CarbonImmutable::now();

            // Una fila histórica o insertada por otra vía tampoco acredita la decisión
            // independiente de D-12. Su entrega permanece bloqueada hasta existir
            // un expediente de préstamo aprobado y verificable.
            if ((int) $recurso->area_id !== (int) $reserva->operacion->area_id
                || ($recurso->proceso_id !== null && (int) $recurso->proceso_id !== (int) $reserva->operacion->proceso_id)) {
                throw ValidationException::withMessages(['estado' => 'La entrega requiere una aprobación independiente del préstamo entre áreas o procesos.']);
            }

            if ($reserva->operacion->estado !== EstadoOperacion::EnEjecucion) {
                throw ValidationException::withMessages(['estado' => "La operación {$reserva->operacion->codigo} debe estar en ejecución para entregar el recurso."]);
            }
            if ($impedimento = $this->autorizacion->impedimentoParaContinuar($reserva->operacion, 'entregar el recurso')) {
                throw ValidationException::withMessages(['estado' => $impedimento]);
            }
            if ($reserva->actividad !== null && $reserva->actividad->estado->terminal()) {
                throw ValidationException::withMessages(['estado' => "La actividad {$reserva->actividad->codigo} está «{$reserva->actividad->estado->etiqueta()}»: no puede entregarse el recurso."]);
            }
            if (! $recurso->estado->habilitado()) {
                throw ValidationException::withMessages(['estado' => "El recurso está «{$recurso->estado->etiqueta()}»: no puede entregarse."]);
            }
            // El activo M3 está bloqueado (bloquearRecursoConActivo): un cambio técnico concurrente espera o ya es visible.
            if ($impedimento = $recurso->impedimentoTecnico()) {
                throw ValidationException::withMessages(['estado' => $impedimento]);
            }
            if ($ahora->lt($reserva->inicio)) {
                throw ValidationException::withMessages(['estado' => "La reserva aún no ha comenzado: {$reserva->codigo} empieza el "
                    .$reserva->inicio->timezone(Operacion::ZONA)->format('d/m/Y H:i').': no puede entregarse antes. Para adelantar el uso, cancélala y registra una nueva reserva.']);
            }
            if ($reserva->fin->lte($ahora)) {
                throw ValidationException::withMessages(['estado' => "El período de la reserva {$reserva->codigo} ya terminó: cancélala y registra una nueva. La entrega solo se registra dentro del período autorizado."]);
            }
            $receptor = $receptorId === null ? null : $this->responsables->receptores($reserva)->firstWhere('id', $receptorId);
            if ($receptor === null) {
                throw ValidationException::withMessages(['receptor_id' => 'Selecciona un receptor autorizado: el supervisor de la orden o el responsable de una actividad abierta de esa orden, con cuenta activa.']);
            }

            // Todo con el recurso bloqueado y lecturas bloqueantes (datos actuales, no la instantánea).
            $entregadas = $this->ocupacion->entregadas($recurso->id, bloquear: true);
            $entregada = (int) $entregadas->sum(fn (Reserva $r) => $r->cantidadPendiente());
            if ($entregada + $reserva->cantidad > $recurso->cantidad_total) {
                $vencidos = $entregadas->filter(fn (Reserva $r) => $r->usoVencido($ahora))->sortBy('codigo')->pluck('codigo');
                throw ValidationException::withMessages(['estado' => 'No hay unidades libres para entregar: '.$recurso->formatearCantidad($entregada).' ya están en uso'
                    .($vencidos->isNotEmpty() ? ', incluidos usos vencidos sin devolver ('.$vencidos->implode(', ').'). Registra primero su devolución' : '').'.']);
            }
            // Desde ahora hasta el fin, junto con las demás reservas vigentes que se cruzan.
            $otras = $this->ocupacion->vigentes($recurso->id, $ahora, $reserva->fin, $reserva->id, bloquear: true);
            $ocupada = $this->ocupacion->maxima($otras, $ahora, $reserva->fin, $ahora);
            if ($ocupada + $reserva->cantidad > $recurso->cantidad_total) {
                throw ValidationException::withMessages(['estado' => CrearReserva::mensajeConflicto($recurso, $ocupada, $this->ocupacion->conflictos($otras, $ahora, $reserva->fin, $ahora))]);
            }

            $reserva->forceFill(['estado' => EstadoReserva::EnUso, 'activada_por_id' => $actor->id, 'activada_at' => $ahora])->save();
            $movimiento = $this->movimiento($reserva, TipoMovimientoReserva::Entrega, (int) $reserva->cantidad, (int) $reserva->cantidad,
                $actor, $receptor->id, $ahora, $observaciones, $token, $huella);
            $this->registrar('recurso.reserva_activada', $actor, $reserva, EstadoReserva::Reservada, $movimiento);

            return $movimiento;
        });
    }

    /**
     * M9.3: registra la devolución de unidades entregadas. Quien registra es quien recibe la devolución;
     * `responsable_id` es quien devuelve. Se admite después del fin del período (devolución tardía).
     *
     * @param  array{cantidad?: int|string|null, responsable_id?: int|string|null, observaciones?: ?string, token_envio?: ?string}  $datos
     */
    public function devolver(User $actor, Reserva $reserva, array $datos): MovimientoReserva
    {
        $token = $this->token($datos);
        $cantidad = isset($datos['cantidad']) && ctype_digit((string) $datos['cantidad']) ? (int) $datos['cantidad'] : 0;
        $responsableId = isset($datos['responsable_id']) && ctype_digit((string) $datos['responsable_id']) ? (int) $datos['responsable_id'] : null;
        $observaciones = $this->observaciones($datos);
        $huella = hash('sha256', json_encode([(int) $reserva->getKey(), 'devolucion', $cantidad, $responsableId, $observaciones]));

        return $this->idempotente($actor, $reserva, $token, $huella, function () use ($actor, $reserva, $token, $huella, $cantidad, $responsableId, $observaciones) {
            $reserva = $this->bloquear($reserva);
            if ($existente = $this->movimientoPrevio($actor, $reserva, $token, $huella)) {
                return $existente;
            }

            return $this->registrarDevolucion($actor, $reserva, $cantidad, $responsableId, $observaciones, $token, $huella, false);
        });
    }

    /**
     * Flujo heredado «Liberar recurso»: solo regulariza reservas en uso anteriores a M9.3 (sin movimiento de entrega)
     * con una devolución total documentada; quien devuelve queda nulo porque el dato no existe. Con una entrega M9.3
     * o devoluciones parciales se rechaza: se exige el formulario de devolución.
     */
    public function liberar(User $actor, Reserva $reserva): MovimientoReserva
    {
        return DB::transaction(function () use ($actor, $reserva) {
            $reserva = $this->bloquear($reserva);
            // Con devoluciones parciales, las unidades restantes se resuelven con una devolución explícita
            // (cantidad y quién devuelve): «Liberar» no puede dar por devuelto lo que sigue sin resolver.
            Gate::forUser($actor)->authorize('gestiona', $reserva->recurso);
            if ($reserva->devolucionParcial()) {
                throw ValidationException::withMessages(['estado' => "La reserva {$reserva->codigo} tiene una devolución parcial y aún hay unidades sin resolver (pendiente: "
                    .$reserva->recurso->formatearCantidad($reserva->cantidadPendiente()).'). Registra su devolución indicando la cantidad y quién devuelve; la reserva se liberará al completarse.']);
            }
            // Entrega registrada en M9.3: la devolución se documenta con el formulario (cantidad, quién devuelve y token).
            // «Liberar» solo regulariza en uso heredadas, sin movimiento de entrega, con su regla anterior.
            if ($reserva->estado === EstadoReserva::EnUso
                && MovimientoReserva::query()->where('reserva_id', $reserva->id)->whereNotNull('reserva_entregada_id')->exists()) {
                throw ValidationException::withMessages(['estado' => "La reserva {$reserva->codigo} tiene unidades entregadas sin devolver (pendiente: "
                    .$reserva->recurso->formatearCantidad($reserva->cantidadPendiente()).'). Registra la devolución indicando la cantidad y quién devuelve; la reserva se liberará al completarse.']);
            }
            $token = (string) Str::uuid();

            return $this->registrarDevolucion($actor, $reserva, $reserva->cantidadPendiente(), null, null, $token, hash('sha256', $token), true);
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
            // M11.2: aviso al responsable de la actividad vinculada, sin el motivo (puede contener comentarios sensibles).
            if ($reserva->actividad_id !== null) {
                $actividad = Actividad::query()->find($reserva->actividad_id, ['id', 'codigo', 'responsable_id']);
                $this->notificar->despuesDelCommit('reserva.cancelada', 'actividad', $actividad->id, 'reserva-'.$reserva->id.'-cancelada',
                    [$actividad->responsable_id], $actor, "Reserva {$reserva->codigo} cancelada", "Actividad {$actividad->codigo} · {$reserva->periodoLocal()}");
            }

            return $reserva;
        });
    }

    /**
     * Usado también por la cancelación de órdenes y actividades (M9.4, con la reserva ya bloqueada). La referencia
     * (origen y transición M5) entra en la bitácora; el motivo nunca.
     *
     * @param  array{origen?: string, transicion_id?: int}  $referencia
     */
    public function marcarCancelada(User $actor, Reserva $reserva, string $motivo, array $referencia = []): void
    {
        $reserva->forceFill([
            'estado' => EstadoReserva::Cancelada,
            'motivo_cancelacion' => $motivo,
            'cancelada_por_id' => $actor->id,
            'cancelada_at' => now(),
        ])->save();
        $this->registrar('recurso.reserva_cancelada', $actor, $reserva, EstadoReserva::Reservada, extra: $referencia === [] ? [] : [
            'origen_cancelacion' => ['antes' => null, 'despues' => $referencia['origen']],
            'transicion_id' => ['antes' => null, 'despues' => $referencia['transicion_id']],
            'actividad_id' => ['antes' => null, 'despues' => $reserva->actividad_id],
        ]);
    }

    private function registrarDevolucion(User $actor, Reserva $reserva, int $cantidad, ?int $responsableId, ?string $observaciones,
        string $token, string $huella, bool $responsableHeredado): MovimientoReserva
    {
        Gate::forUser($actor)->authorize('gestiona', $reserva->recurso);
        if ($reserva->estado !== EstadoReserva::EnUso) {
            throw ValidationException::withMessages(['estado' => "La reserva {$reserva->codigo} está «{$reserva->estado->etiqueta()}»: no tiene unidades entregadas pendientes de devolución. Actualiza la página."]);
        }
        Gate::forUser($actor)->authorize('liberar', $reserva);
        $pendiente = $reserva->cantidadPendiente();
        if ($cantidad < 1) {
            throw ValidationException::withMessages(['cantidad' => 'Indica cuántas unidades se devuelven (al menos 1).']);
        }
        if ($cantidad > $pendiente) {
            throw ValidationException::withMessages(['cantidad' => 'La cantidad supera las unidades pendientes: quedan '.$reserva->recurso->formatearCantidad($pendiente).' por devolver.']);
        }
        // Quien devuelve: obligatorio en el formulario; el flujo heredado usa el receptor de la entrega si existe.
        if (! $responsableHeredado || $responsableId !== null) {
            if ($responsableId === null || ! $this->responsables->quienesDevuelven($reserva)->contains('id', $responsableId)) {
                throw ValidationException::withMessages(['responsable_id' => 'Selecciona quién devuelve: el receptor de la entrega u otro responsable autorizado de la orden.']);
            }
        }

        $ahora = CarbonImmutable::now();
        $devuelta = (int) $reserva->cantidad_devuelta + $cantidad;
        $completa = $devuelta === (int) $reserva->cantidad;
        $reserva->forceFill(['cantidad_devuelta' => $devuelta] + ($completa
            ? ['estado' => EstadoReserva::Liberada, 'liberada_por_id' => $actor->id, 'liberada_at' => $ahora] : []))->save();
        $movimiento = $this->movimiento($reserva, TipoMovimientoReserva::Devolucion, $cantidad, (int) $reserva->cantidad - $devuelta,
            $actor, $responsableId, $ahora, $observaciones, $token, $huella);
        $this->registrar($completa ? 'recurso.reserva_liberada' : 'recurso.reserva_devuelta_parcial', $actor, $reserva, EstadoReserva::EnUso, $movimiento);

        return $movimiento;
    }

    private function movimiento(Reserva $reserva, TipoMovimientoReserva $tipo, int $cantidad, int $pendiente, User $actor, ?int $responsableId,
        CarbonImmutable $instante, ?string $observaciones, string $token, string $huella): MovimientoReserva
    {
        $movimiento = (new MovimientoReserva)->forceFill([
            'reserva_id' => $reserva->id, 'recurso_id' => $reserva->recurso_id, 'operacion_id' => $reserva->operacion_id,
            'tipo' => $tipo, 'cantidad' => $cantidad, 'pendiente_despues' => $pendiente,
            'actor_id' => $actor->id, 'responsable_id' => $responsableId, 'ocurrido_at' => $instante,
            'observaciones' => $observaciones, 'token_envio' => $token, 'huella_envio' => $huella,
            'reserva_entregada_id' => $tipo === TipoMovimientoReserva::Entrega ? $reserva->id : null,
        ]);
        $movimiento->save();
        $movimiento->forceFill(['codigo' => sprintf('MOV-%d-%05d', now(Operacion::ZONA)->year, $movimiento->id)])->save();

        return $movimiento->setRelation('reserva', $reserva);
    }

    /**
     * Un reenvío idéntico (mismo actor, reserva y contenido) devuelve el movimiento ya registrado
     * (wasRecentlyCreated = false); cualquier otro uso del token se rechaza sin revelar el movimiento.
     */
    private function movimientoPrevio(User $actor, Reserva $reserva, string $token, string $huella): ?MovimientoReserva
    {
        // E2.3A: sin FOR UPDATE sobre un token inexistente (bloqueo de hueco en movimientos_reserva_token_envio_unique
        // que interbloqueaba entregas de reservas distintas al insertar el movimiento). La reserva y el recurso ya están
        // bloqueados (serializan los reenvíos del mismo formulario) y la instantánea nace después; otras carreras las
        // decide el índice UNIQUE (idempotente(), con lectura nueva). Una fila existente se bloquea por su clave primaria.
        $existente = MovimientoReserva::query()->where('token_envio', $token)->first();
        $existente = $existente === null ? null : MovimientoReserva::query()->lockForUpdate()->find($existente->id);
        if ($existente === null) {
            return null;
        }
        if ((int) $existente->actor_id !== (int) $actor->id || (int) $existente->reserva_id !== (int) $reserva->id || ! hash_equals((string) $existente->huella_envio, $huella)) {
            throw ValidationException::withMessages(['token_envio' => 'Este formulario ya se utilizó para otro movimiento. Actualiza la página.']);
        }
        Gate::forUser($actor)->authorize('gestiona', $reserva->recurso);

        return $existente->setRelation('reserva', $reserva);
    }

    /** La unicidad del token resuelve carreras entre conexiones; el reintento solo devuelve datos propios. */
    private function idempotente(User $actor, Reserva $reserva, string $token, string $huella, callable $operacion): MovimientoReserva
    {
        try {
            return DB::transaction($operacion);
        } catch (UniqueConstraintViolationException) {
            $existente = MovimientoReserva::query()->where('token_envio', $token)->first();
            if ($existente !== null && (int) $existente->actor_id === (int) $actor->id && (int) $existente->reserva_id === (int) $reserva->getKey()
                && hash_equals((string) $existente->huella_envio, $huella)) {
                Gate::forUser($actor)->authorize('gestiona', $reserva->recurso);

                return $existente;
            }
            throw ValidationException::withMessages(['estado' => 'El movimiento ya se había registrado o la reserva cambió mientras se procesaba. Actualiza la página.']);
        }
    }

    private function token(array $datos): string
    {
        $token = (string) ($datos['token_envio'] ?? Str::uuid());
        if (! Str::isUuid($token)) {
            throw ValidationException::withMessages(['token_envio' => 'El formulario no es válido o expiró. Actualiza la página.']);
        }

        return strtolower($token);
    }

    private function observaciones(array $datos): ?string
    {
        $texto = trim((string) ($datos['observaciones'] ?? ''));

        return $texto === '' ? null : mb_substr($texto, 0, 1000);
    }

    /** Mismo orden que CrearReserva: operación → actividad → activo M3 → recurso → reserva. */
    private function bloquear(Reserva $reserva): Reserva
    {
        $operacion = Operacion::query()->lockForUpdate()->findOrFail($reserva->operacion_id);
        $actividad = $reserva->actividad_id ? Actividad::query()->lockForUpdate()->find($reserva->actividad_id) : null;
        $recurso = CrearReserva::bloquearRecursoConActivo((int) $reserva->recurso_id, 'estado');
        $bloqueada = Reserva::query()->lockForUpdate()->findOrFail($reserva->getKey());

        return $bloqueada->setRelation('operacion', $operacion)->setRelation('actividad', $actividad)->setRelation('recurso', $recurso);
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

    private function registrar(string $accion, User $actor, Reserva $reserva, EstadoReserva $anterior, ?MovimientoReserva $movimiento = null, array $extra = []): void
    {
        $this->auditoria->registrarRecurso($accion, $reserva->recurso, $actor, ['reserva'], [
            'reserva_id' => ['antes' => null, 'despues' => $reserva->id],
            'reserva_estado' => ['antes' => $anterior->value, 'despues' => $reserva->estado->value],
            'operacion_id' => ['antes' => null, 'despues' => $reserva->operacion_id],
        ] + ($movimiento === null ? [] : [
            'movimiento_id' => ['antes' => null, 'despues' => $movimiento->id],
            'cantidad' => ['antes' => null, 'despues' => $movimiento->cantidad],
            'pendiente' => ['antes' => null, 'despues' => $movimiento->pendiente_despues],
            'responsable_id' => ['antes' => null, 'despues' => $movimiento->responsable_id],
        ]) + $extra);
    }
}
