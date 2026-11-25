<?php

namespace App\Actions\Operaciones;

use App\Actions\Recursos\ValidarReservasEnPeriodo;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Models\Operacion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ActualizarOperacion
{
    /** Cambios cuyo antes/después se audita: identificadores, prioridad y fechas; nunca textos libres. */
    private const CON_VALORES = ['area_id', 'supervisor_id', 'prioridad', 'fecha_inicio', 'fecha_limite', 'proceso_id', 'subarea_id', 'activo_id'];

    public function __construct(
        private RegistrarAuditoria $auditoria,
        private VerificarResponsablesOperacion $responsables,
        private ValidarReservasEnPeriodo $reservas,
        private ResolverContextoOperacion $contexto,
    ) {}

    /**
     * Si $datos no trae `proceso_id`, el contexto de la orden se conserva tal cual (compatibilidad con el
     * formulario actual). Si lo trae, proceso, subárea y activo se tratan como una unidad.
     *
     * @param  array{nombre: string, objetivo: string, descripcion: ?string, area_id: ?int, supervisor_id: int, prioridad: string, fecha_inicio: string, fecha_limite: string, proceso_id?: ?int, subarea_id?: ?int, activo_id?: ?int}  $datos
     */
    public function ejecutar(User $actor, Operacion $operacion, array $datos, ?string $motivoReprogramacion = null): Operacion
    {
        return DB::transaction(function () use ($actor, $operacion, $datos, $motivoReprogramacion) {
            $operacion = Operacion::query()->lockForUpdate()->findOrFail($operacion->getKey());
            Gate::forUser($actor)->authorize('update', $operacion);

            $areaId = $datos['area_id'] ?? (int) $operacion->area_id;
            if ($areaId !== (int) $operacion->area_id && $operacion->estado !== EstadoOperacion::Borrador) {
                // Las actividades, recursos e incidencias (M4–M6) dependen del área desde la planificación.
                throw ValidationException::withMessages(['area_id' => 'El área solo puede cambiarse mientras la operación está en borrador.']);
            }
            if ($areaId !== (int) $operacion->area_id && $operacion->actividades()->where('estado', '!=', EstadoActividad::Cancelada->value)->exists()) {
                // Los responsables de las actividades pertenecen al área actual.
                throw ValidationException::withMessages(['area_id' => 'El área no puede cambiarse porque la operación ya tiene actividades con responsables de esa área.']);
            }
            if ($areaId !== (int) $operacion->area_id || $datos['supervisor_id'] !== (int) $operacion->supervisor_id) {
                $this->responsables->verificar($actor, $areaId, $datos['supervisor_id']);
            }

            $contexto = array_key_exists('proceso_id', $datos)
                ? $this->contexto->ejecutar($actor, $datos['proceso_id'], $datos['subarea_id'] ?? null, $datos['activo_id'] ?? null, $operacion)
                : [];
            // M5.2: si cambia el supervisor o el proceso, el supervisor debe tener asignado el proceso resultante.
            $procesoFinal = array_key_exists('proceso_id', $contexto) ? $contexto['proceso_id'] : ($operacion->proceso_id === null ? null : (int) $operacion->proceso_id);
            if ($datos['supervisor_id'] !== (int) $operacion->supervisor_id || $procesoFinal !== ($operacion->proceso_id === null ? null : (int) $operacion->proceso_id)) {
                $this->responsables->supervisorDelProceso($datos['supervisor_id'], $procesoFinal);
            }

            $operacion->forceFill($contexto + [
                'nombre' => $datos['nombre'],
                'objetivo' => $datos['objetivo'],
                'descripcion' => $datos['descripcion'],
                'area_id' => $areaId,
                'supervisor_id' => $datos['supervisor_id'],
                'prioridad' => $datos['prioridad'],
                'fecha_inicio' => $datos['fecha_inicio'],
                'fecha_limite' => $datos['fecha_limite'],
            ]);
            $campos = array_keys($operacion->getDirty());

            $valores = [];
            foreach (array_intersect($campos, self::CON_VALORES) as $campo) {
                $valores[$campo] = ['antes' => $operacion->getRawOriginal($campo), 'despues' => $operacion->getAttributes()[$campo]];
            }

            $reprogramada = array_intersect($campos, ['fecha_inicio', 'fecha_limite']) !== [];
            if ($reprogramada && $operacion->estado->reprogramarRequiereMotivo() && mb_strlen((string) $motivoReprogramacion) < 5) {
                throw ValidationException::withMessages([
                    'motivo_reprogramacion' => 'Indica el motivo de la reprogramación (al menos 5 caracteres): la operación está '
                        .mb_strtolower($operacion->estado->etiqueta()).'.',
                ]);
            }
            if ($reprogramada) {
                $this->exigirActividadesDentroDelPeriodo($operacion, $datos['fecha_inicio'], $datos['fecha_limite']);
                $this->reservas->exigir(fn () => $operacion->reservas(), $datos['fecha_inicio'], $datos['fecha_limite'], 'operación');
            }
            // Después de las actividades, para respetar el orden de bloqueo operación → actividades → recursos → reservas.
            if ($areaId !== (int) $operacion->getRawOriginal('area_id') && $this->reservas->hayVigentes(fn () => $operacion->reservas())) {
                // Los recursos reservados pertenecen al área actual (sin préstamos entre áreas).
                throw ValidationException::withMessages(['area_id' => 'El área no puede cambiarse porque la operación tiene reservas vigentes de recursos de esa área.']);
            }
            $anteriores = [$operacion->getRawOriginal('fecha_inicio'), $operacion->getRawOriginal('fecha_limite')];
            $operacion->save();

            if ($reprogramada) {
                // Historial propio con el motivo; la bitácora genérica solo conserva las fechas.
                $operacion->reprogramaciones()->forceCreate([
                    'estado' => $operacion->estado,
                    'fecha_inicio_anterior' => $anteriores[0],
                    'fecha_limite_anterior' => $anteriores[1],
                    'fecha_inicio_nueva' => $operacion->getRawOriginal('fecha_inicio'),
                    'fecha_limite_nueva' => $operacion->getRawOriginal('fecha_limite'),
                    'motivo' => $motivoReprogramacion,
                    'user_id' => $actor->id,
                ]);
            }

            if ($campos !== []) {
                $this->auditoria->registrarOperacion('operacion.actualizada', $operacion, $actor, $campos, $valores);
            }

            return $operacion;
        });
    }

    /** Las actividades no canceladas deben seguir dentro del período de su operación. */
    private function exigirActividadesDentroDelPeriodo(Operacion $operacion, string $inicio, string $limite): void
    {
        $fuera = $operacion->actividades()->where('estado', '!=', EstadoActividad::Cancelada->value)
            ->where(fn ($q) => $q->where('fecha_inicio', '<', $inicio)->orWhere('fecha_limite', '>', $limite))
            ->lockForUpdate()->orderBy('codigo')->pluck('codigo');

        if ($fuera->isNotEmpty()) {
            throw ValidationException::withMessages([
                'fecha_limite' => 'Las actividades '.$fuera->take(5)->implode(', ').($fuera->count() > 5 ? '…' : '')
                    .' quedarían fuera del nuevo período. Reprográmalas o cancélalas antes de cambiar las fechas de la operación.',
            ]);
        }
    }
}
