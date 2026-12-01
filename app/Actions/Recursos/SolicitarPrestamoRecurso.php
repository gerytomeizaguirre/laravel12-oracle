<?php

namespace App\Actions\Recursos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\Rol;
use App\Models\Operacion;
use App\Models\Recurso;
use App\Models\Reserva;
use App\Models\SolicitudPrestamoRecurso;
use App\Models\User;
use App\Queries\Recursos\DisponibilidadRecurso;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Registra únicamente una solicitud pendiente. No crea reservas ni consume capacidad.
 * El aprobador y las designaciones excepcionales de D-12 siguen pendientes de ratificación.
 */
class SolicitarPrestamoRecurso
{
    /** Respuesta única para códigos inexistentes y para cualquier rechazo sobre un recurso fuera del alcance. */
    public const NO_DISPONIBLE = 'El recurso no está disponible para préstamo.';

    public function __construct(
        private RegistrarAuditoria $auditoria,
        private DisponibilidadRecurso $disponibilidad,
    ) {}

    /** @param array{codigo_recurso: string, operacion_id: int, cantidad: int, inicio: CarbonImmutable, fin: CarbonImmutable, finalidad: string, token_envio: string} $datos */
    public function ejecutar(User $actor, array $datos): SolicitudPrestamoRecurso
    {
        if ($actor->rolDefinido() !== Rol::Supervisor || ! $actor->activo || ! Str::isUuid($datos['token_envio'])) {
            throw new AuthorizationException;
        }
        $token = strtolower($datos['token_envio']);
        $codigo = trim($datos['codigo_recurso']);
        $finalidad = trim($datos['finalidad']);
        if (mb_strlen($finalidad) < 10 || mb_strlen($finalidad) > 500) {
            throw ValidationException::withMessages(['finalidad' => 'Indica una finalidad de 10 a 500 caracteres.']);
        }
        if ($datos['inicio']->gte($datos['fin']) || $datos['fin']->lte(now())) {
            throw ValidationException::withMessages(['fin' => 'Indica un período futuro válido [inicio, fin).']);
        }
        $huella = hash('sha256', json_encode([
            $codigo, $datos['operacion_id'], $datos['cantidad'],
            $datos['inicio']->format('Y-m-d H:i:s'), $datos['fin']->format('Y-m-d H:i:s'), $finalidad,
        ], JSON_THROW_ON_ERROR));

        try {
            return DB::transaction(function () use ($actor, $datos, $token, $codigo, $finalidad, $huella) {
                $operacion = Operacion::query()->lockForUpdate()->find($datos['operacion_id']);
                if ($operacion === null || ! $actor->supervisaArea((int) $operacion->area_id)
                    || ! $operacion->procesoAlAlcance($actor) || ! $actor->can('view', $operacion)) {
                    throw new AuthorizationException;
                }
                // El período depende solo de la orden: se valida antes de buscar el recurso para no distinguir códigos.
                [$desde, $hasta] = Reserva::limitesDeFechas($operacion->fecha_inicio->format('Y-m-d'), $operacion->fecha_limite->format('Y-m-d'));
                if ($datos['inicio']->lt($desde) || $datos['fin']->gt($hasta)
                    || $datos['inicio']->lt(now(Operacion::ZONA)->startOfDay()->utc())) {
                    throw ValidationException::withMessages(['inicio' => 'El préstamo debe estar dentro del período de la orden y no comenzar antes de hoy.']);
                }
                $recurso = Recurso::query()->where('codigo', $codigo)->lockForUpdate()->first();
                if ($recurso === null) {
                    throw ValidationException::withMessages(['codigo_recurso' => self::NO_DISPONIBLE]);
                }
                // Un recurso fuera del alcance del solicitante (RecursoPolicy::view) no revela existencia, estado,
                // capacidad ni disponibilidad: cualquier rechazo responde igual que un código inexistente.
                $ajeno = ! $actor->can('view', $recurso);
                $rechazar = fn (string $campo, string $mensaje) => throw ValidationException::withMessages(
                    $ajeno ? ['codigo_recurso' => self::NO_DISPONIBLE] : [$campo => $mensaje]);
                $esPrestamo = (int) $recurso->area_id !== (int) $operacion->area_id
                    || ($recurso->proceso_id !== null && (int) $recurso->proceso_id !== (int) $operacion->proceso_id);
                if (! $esPrestamo) {
                    $rechazar('codigo_recurso', 'Este caso corresponde a una reserva ordinaria del recurso.');
                }
                if (! $operacion->area()->where('activo', true)->exists()
                    || ($operacion->proceso_id !== null && ! $operacion->proceso()->where('activo', true)->exists())
                    || ($operacion->subarea_id !== null && ! $operacion->subarea()->where('activo', true)->exists())
                    || ! $recurso->area()->where('activo', true)->exists()
                    || ($recurso->proceso_id !== null && ! $recurso->proceso()->where('activo', true)->exists())
                    || ($recurso->subarea_id !== null && ! $recurso->subarea()->where('activo', true)->exists())) {
                    $rechazar('codigo_recurso', 'Una estructura del préstamo está inactiva.');
                }
                if (! in_array($operacion->estado, CrearReserva::ESTADOS_OPERACION, true)
                    || ! $recurso->estado->habilitado() || $recurso->impedimentoTecnico() !== null) {
                    $rechazar('codigo_recurso', 'La orden o el recurso no admite un préstamo nuevo.');
                }
                if ($datos['cantidad'] < 1 || $datos['cantidad'] > $recurso->cantidad_total
                    || ($recurso->esIndividual() && $datos['cantidad'] !== 1)) {
                    $rechazar('cantidad', 'La cantidad no corresponde a la capacidad del recurso.');
                }
                $previa = SolicitudPrestamoRecurso::query()->where('token_envio', $token)->first();
                if ($previa !== null) {
                    return $this->reenvio($previa, $actor, $huella);
                }
                $disponible = $this->disponibilidad->consultar($recurso, $datos['inicio'], $datos['fin'], $datos['cantidad']);
                if (! $disponible['verificable'] || ! $disponible['reservable']) {
                    $rechazar('cantidad', 'El recurso no tiene disponibilidad verificable en el período solicitado.');
                }
                $solicitud = (new SolicitudPrestamoRecurso)->forceFill([
                    'recurso_id' => $recurso->id, 'operacion_id' => $operacion->id,
                    'solicitante_id' => $actor->id, 'cantidad' => $datos['cantidad'],
                    'inicio' => $datos['inicio'], 'fin' => $datos['fin'], 'finalidad' => $finalidad,
                    'estado' => 'pendiente', 'token_envio' => $token, 'huella_envio' => $huella,
                ]);
                $solicitud->save();
                $this->auditoria->registrarRecurso('recurso.prestamo_solicitado', $recurso, $actor, ['solicitud_prestamo'], [
                    'solicitud_prestamo_id' => ['antes' => null, 'despues' => $solicitud->id],
                    'operacion_id' => ['antes' => null, 'despues' => $operacion->id],
                ]);

                return $solicitud;
            });
        } catch (UniqueConstraintViolationException) {
            $previa = SolicitudPrestamoRecurso::query()->where('token_envio', $token)->first();
            if ($previa !== null) {
                return $this->reenvio($previa, $actor, $huella);
            }
            throw ValidationException::withMessages(['token_envio' => 'El formulario ya fue utilizado. Actualiza la página.']);
        }
    }

    private function reenvio(SolicitudPrestamoRecurso $previa, User $actor, string $huella): SolicitudPrestamoRecurso
    {
        if ((int) $previa->solicitante_id !== (int) $actor->id || ! hash_equals($previa->huella_envio, $huella)) {
            throw ValidationException::withMessages(['token_envio' => 'El formulario ya fue utilizado con otros datos.']);
        }

        return $previa;
    }
}
