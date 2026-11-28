<?php

namespace App\Actions\Mantenimiento;

use App\Actions\Actividades\CrearActividad;
use App\Actions\Operaciones\CrearOperacion;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Actions\Seguridad\RegistrarEnvioUnico;
use App\Enums\OrigenCorrectivo;
use App\Models\Operacion;
use App\Models\OrdenCorrectiva;
use App\Models\Proceso;
use App\Models\Ticket;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * M6.4: registra una necesidad de mantenimiento correctivo como una orden del modelo central de M5.
 *
 * En una sola transacción (o nada):
 * 1. Orden M5 en borrador mediante CrearOperacion: mismas reglas de área a cargo, supervisor del área y del proceso,
 *    y contexto proceso → subárea → activo (ResolverContextoOperacion). El área es la del proceso: no se elige aparte.
 * 2. Actividad de diagnóstico y reparación del Operador ejecutor mediante CrearActividad (mismas reglas de responsable).
 * 3. Registro correctivo inmutable: falla reportada, instante, solicitante original y origen manual o ticket.
 *
 * No exige plan ni ocurrencia preventiva, no planifica ni solicita autorizaciones: la orden sigue M5.3/M5.4.
 * Un reenvío del mismo formulario (token_envio de la orden) devuelve la orden ya creada sin duplicar nada.
 */
class RegistrarMantenimientoCorrectivo
{
    public function __construct(
        private CrearOperacion $crearOperacion,
        private CrearActividad $crearActividad,
        private RegistrarAuditoria $auditoria,
        private RegistrarEnvioUnico $envio,
    ) {}

    /**
     * @param  array{titulo: string, falla_reportada: string, fecha_reporte: string, proceso_id: int, subarea_id: ?int, activo_id: ?int, supervisor_id: int, ejecutor_id: int, prioridad: string, fecha_inicio: string, fecha_limite: string}  $datos
     */
    public function ejecutar(User $actor, array $datos, ?string $token = null, ?Ticket $ticket = null): Operacion
    {
        return $this->envio->ejecutar(Operacion::class, $actor, $token, fn () => DB::transaction(fn () => $this->registrar($actor, $datos, $token, $ticket)));
    }

    private function registrar(User $actor, array $datos, ?string $token, ?Ticket $ticket): Operacion
    {
        Gate::forUser($actor)->authorize('create', Operacion::class);

        if ($ticket && ((int) $datos['proceso_id'] !== (int) $ticket->proceso_id
            || $datos['subarea_id'] !== $ticket->subarea_id || $datos['activo_id'] !== $ticket->activo_id
            || $datos['falla_reportada'] !== $ticket->descripcion || $datos['titulo'] !== $ticket->titulo
            || $datos['prioridad'] !== $ticket->prioridad?->value)) {
            throw ValidationException::withMessages(['ticket' => 'El contexto de la orden debe coincidir con el ticket original.']);
        }

        // Instante del reporte en la zona de presentación; se guarda en UTC. No se admiten reportes futuros.
        $reporte = $ticket ? CarbonImmutable::instance($ticket->created_at)->utc()
            : CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $datos['fecha_reporte'], Operacion::ZONA)->utc();
        if ($reporte->greaterThan(CarbonImmutable::now()->addMinute())) {
            throw ValidationException::withMessages(['fecha_reporte' => 'La fecha del reporte no puede estar en el futuro.']);
        }
        if ($reporte->lessThan(CarbonImmutable::parse(Operacion::INSTANTE_MINIMO_UTC, 'UTC'))) {
            throw ValidationException::withMessages(['fecha_reporte' => 'La fecha indicada está fuera del rango temporal admitido para este registro.']);
        }
        if ($datos['fecha_inicio'] < $reporte->timezone(Operacion::ZONA)->toDateString()) {
            throw ValidationException::withMessages(['fecha_inicio' => 'La orden no puede comenzar antes del día en que se reportó la falla.']);
        }

        // El área responsable es la del proceso (como en M6.2). Proceso al alcance: lo revalida ResolverContextoOperacion.
        $proceso = Proceso::query()->find($datos['proceso_id'], ['id', 'area_id', 'activo']);
        if ($proceso === null || ! Proceso::query()->seleccionablesPara($actor)->whereKey($proceso->id)->exists()) {
            throw ValidationException::withMessages(['proceso_id' => 'Selecciona uno de los procesos activos a los que tienes acceso.']);
        }
        if ($proceso->area_id === null) {
            throw ValidationException::withMessages(['proceso_id' => 'El proceso no tiene un área responsable: asígnala antes de registrar correctivos.']);
        }

        $operacion = $this->crearOperacion->ejecutar($actor, [
            'nombre' => $datos['titulo'],
            'objetivo' => 'Mantenimiento correctivo: diagnosticar y reparar la falla reportada el '.$reporte->timezone(Operacion::ZONA)->format('d/m/Y H:i').'.',
            'descripcion' => null,
            'area_id' => (int) $proceso->area_id,
            'supervisor_id' => $datos['supervisor_id'],
            'prioridad' => $datos['prioridad'],
            'fecha_inicio' => $datos['fecha_inicio'],
            'fecha_limite' => $datos['fecha_limite'],
            'proceso_id' => $datos['proceso_id'],
            'subarea_id' => $datos['subarea_id'],
            'activo_id' => $datos['activo_id'],
        ], false, $token);

        try {
            $actividad = $this->crearActividad->ejecutar($actor, $operacion->id, [
                'nombre' => 'Diagnóstico y reparación de la falla',
                'descripcion' => 'Diagnosticar la falla reportada, repararla y registrar la intervención técnica correctiva.',
                'responsable_id' => $datos['ejecutor_id'],
                'prioridad' => $datos['prioridad'],
                'fecha_inicio' => $datos['fecha_inicio'],
                'fecha_limite' => $datos['fecha_limite'],
            ]);
        } catch (ValidationException $error) {
            // Los errores del responsable de la actividad se presentan sobre el campo «ejecutor» del formulario.
            $mensajes = [];
            foreach ($error->errors() as $campo => $lista) {
                $mensajes[$campo === 'responsable_id' ? 'ejecutor_id' : $campo] = $lista;
            }
            throw ValidationException::withMessages($mensajes);
        }

        $correctivo = (new OrdenCorrectiva)->forceFill([
            'operacion_id' => $operacion->id,
            'origen' => $ticket ? OrigenCorrectivo::Ticket : OrigenCorrectivo::Manual,
            'ticket_id' => $ticket?->id,
            'falla_reportada' => $datos['falla_reportada'],
            'fecha_reporte' => $reporte,
            'reportado_por_id' => $ticket?->creado_por_id ?? $actor->id,
        ]);
        $correctivo->save();

        $this->auditoria->registrarOperacion('operacion.correctivo_registrado', $operacion, $actor, ['correctivo', 'falla_reportada'], [
            'orden_correctiva_id' => $correctivo->id,
            'origen_correctivo' => $correctivo->origen->value,
            'fecha_reporte' => $reporte->format('Y-m-d H:i'),
            'reportado_por_id' => $correctivo->reportado_por_id,
            'actividad_id' => $actividad->id,
            'ticket_id' => $ticket?->id,
        ]);

        return $operacion->setRelation('ordenCorrectiva', $correctivo);
    }
}
