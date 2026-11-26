<?php

namespace App\Actions\Operaciones;

use App\Actions\Recursos\ValidarReservasEnPeriodo;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Models\Operacion;
use App\Models\Proyecto;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use LogicException;

class ActualizarOperacion
{
    /** Cambios cuyo antes/después se audita: identificadores, prioridad y fechas; nunca textos libres. */
    /** M8.1: datos de la orden central que definen la identidad, el contexto y el período de un proyecto. */
    public const CAMPOS_PROYECTO = ['nombre', 'objetivo', 'area_id', 'proceso_id', 'subarea_id', 'activo_id', 'fecha_inicio', 'fecha_limite'];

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
        return $this->actualizar($actor, $operacion, $datos, $motivoReprogramacion, null);
    }

    /**
     * M8.1: única vía para cambiar los datos protegidos de una orden central de proyecto. La usa solo ActualizarProyecto,
     * que ya bloqueó la orden y el proyecto, validó la versión y publicará la versión N+1 en la misma transacción.
     */
    public function ejecutarDesdeProyecto(User $actor, Operacion $operacion, array $datos, Proyecto $proyecto): Operacion
    {
        return $this->actualizar($actor, $operacion, $datos, null, $proyecto);
    }

    private function actualizar(User $actor, Operacion $operacion, array $datos, ?string $motivoReprogramacion, ?Proyecto $desdeProyecto): Operacion
    {
        return DB::transaction(function () use ($actor, $operacion, $datos, $motivoReprogramacion, $desdeProyecto) {
            $operacion = Operacion::query()->lockForUpdate()->findOrFail($operacion->getKey());
            Gate::forUser($actor)->authorize('update', $operacion);
            $proyecto = Proyecto::query()->where('operacion_id', $operacion->id)->first(['id', 'codigo', 'operacion_id']);
            if ($desdeProyecto !== null && ($proyecto === null || $proyecto->id !== $desdeProyecto->id || $operacion->estado !== EstadoOperacion::Borrador)) {
                throw new LogicException('Solo la ficha del proyecto en borrador puede actualizar los datos protegidos de su orden central.');
            }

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
            // M8.1: en la orden central de un proyecto, identidad, contexto y período son datos versionados del proyecto.
            // El formulario genérico no puede cambiarlos en ningún estado ni rol (enviar el mismo valor no es un cambio).
            $protegidos = array_values(array_intersect($campos, self::CAMPOS_PROYECTO));
            if ($proyecto !== null && $desdeProyecto === null && $protegidos !== []) {
                $mensaje = "Esta orden es la orden central del proyecto {$proyecto->codigo}: nombre, objetivo, área, proceso, subárea, activo y fechas "
                    .($operacion->estado === EstadoOperacion::Borrador
                        ? 'solo se modifican desde la edición del proyecto, que registra una nueva versión.'
                        : 'quedan protegidos desde la planificación; el cambio requerirá un flujo de reautorización que todavía no está disponible.');
                throw ValidationException::withMessages(array_fill_keys($protegidos, $mensaje));
            }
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
