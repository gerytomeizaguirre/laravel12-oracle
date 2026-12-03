<?php

namespace App\Actions\Proyectos;

use App\Actions\Operaciones\ActualizarOperacion;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoPlanificacion;
use App\Enums\ModalidadProyecto;
use App\Enums\TipoEjecucion;
use App\Models\Operacion;
use App\Models\Proyecto;
use App\Models\User;
use App\Models\VersionProyecto;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * M8.1: edita un proyecto mientras su orden central está en borrador (ProyectoPolicy::update, reevaluada sobre filas
 * bloqueadas). Nombre, objetivo y período se guardan en la orden mediante ActualizarOperacion (mismas reglas y auditoría
 * de M5); alcance, modalidad y coordinador en la ficha. Cada edición efectiva publica la versión N+1 con su motivo.
 *
 * - Formulario obsoleto: la versión enviada debe ser la vigente; si otra persona guardó antes, se rechaza sin cambios.
 * - Cambiar el alcance o la modalidad exige motivo.
 * - No cambia estados de M5, ni área, proceso, subárea, activo, supervisor o prioridad. El contexto de un proyecto queda fijo
 *   desde su registro (decisión provisional D-06): ningún formulario lo cambia, ni este ni el genérico de órdenes.
 * - El coordinador resultante se revalida en cada edición efectiva.
 */
class ActualizarProyecto
{
    public const OBSOLETO = 'El proyecto cambió desde que abriste el formulario. Vuelve a cargarlo y revisa la versión vigente antes de guardar.';

    public function __construct(
        private ActualizarOperacion $actualizarOperacion,
        private ValidarCoordinadorProyecto $coordinador,
        private RegistrarAuditoria $auditoria,
    ) {}

    /**
     * @param  array{nombre: string, objetivo: string, alcance: string, modalidad: string, justificacion_mixta?: ?string, coordinador_id: ?int, fecha_inicio: string, fecha_limite: string, motivo: ?string, version: int}  $datos
     */
    public function ejecutar(User $actor, Proyecto $proyecto, array $datos): Proyecto
    {
        return DB::transaction(function () use ($actor, $proyecto, $datos) {
            // Orden de bloqueo fijo: operación → proyecto (CambiarEstadoOperacion bloquea primero la operación).
            $operacion = Operacion::query()->lockForUpdate()->findOrFail($proyecto->operacion_id);
            $proyecto = Proyecto::query()->lockForUpdate()->findOrFail($proyecto->getKey())->setRelation('operacion', $operacion);
            Gate::forUser($actor)->authorize('update', $proyecto);

            if ($datos['version'] !== $proyecto->version) {
                throw ValidationException::withMessages(['version' => self::OBSOLETO]);
            }

            $cambiosOrden = array_keys(array_filter([
                'nombre' => $datos['nombre'] !== $operacion->nombre,
                'objetivo' => $datos['objetivo'] !== $operacion->objetivo,
                'fecha_inicio' => $datos['fecha_inicio'] !== $operacion->getRawOriginal('fecha_inicio'),
                'fecha_limite' => $datos['fecha_limite'] !== $operacion->getRawOriginal('fecha_limite'),
            ]));
            $proyecto->forceFill([
                'alcance' => $datos['alcance'],
                'modalidad' => ModalidadProyecto::from($datos['modalidad']),
                // Fase 2: solo un proyecto mixto conserva justificación; si el formulario no la envía, se mantiene la vigente.
                'justificacion_mixta' => $datos['modalidad'] !== ModalidadProyecto::Mixta->value ? null
                    : (array_key_exists('justificacion_mixta', $datos) ? $datos['justificacion_mixta'] : $proyecto->justificacion_mixta),
                'coordinador_id' => $datos['coordinador_id'],
            ]);
            $cambiosFicha = array_keys($proyecto->getDirty());
            if ($cambiosOrden === [] && $cambiosFicha === []) {
                return $proyecto;
            }

            $motivo = $datos['motivo'] === null ? null : trim($datos['motivo']);
            if (array_intersect($cambiosFicha, ['alcance', 'modalidad']) !== [] && mb_strlen((string) $motivo) < 5) {
                throw ValidationException::withMessages(['motivo' => 'Indica el motivo del cambio de alcance o modalidad (al menos 5 caracteres).']);
            }
            $this->cronogramaCompatible($proyecto, $datos, $cambiosOrden, $cambiosFicha);
            // El coordinador resultante se revalida en toda edición efectiva contra el contexto final de la orden (que este
            // formulario no cambia): una cuenta desactivada o sin alcance vigente se rechaza y no se sustituye automáticamente.
            if ($datos['coordinador_id'] !== null) {
                $this->coordinador->exigir($datos['coordinador_id'], $operacion);
            }

            $fechasAnteriores = ['fecha_inicio' => $operacion->getRawOriginal('fecha_inicio'), 'fecha_limite' => $operacion->getRawOriginal('fecha_limite')];
            if ($cambiosOrden !== []) {
                // Mismas reglas de M5; los datos que este formulario no edita se conservan tal cual.
                $operacion = $this->actualizarOperacion->ejecutarDesdeProyecto($actor, $operacion, [
                    'nombre' => $datos['nombre'],
                    'objetivo' => $datos['objetivo'],
                    'descripcion' => $operacion->descripcion,
                    'area_id' => (int) $operacion->area_id,
                    'supervisor_id' => (int) $operacion->supervisor_id,
                    'prioridad' => $operacion->prioridad->value,
                    'fecha_inicio' => $datos['fecha_inicio'],
                    'fecha_limite' => $datos['fecha_limite'],
                ], $proyecto);
            }

            $anterior = $proyecto->version;
            $valoresFicha = [];
            foreach (array_intersect($cambiosFicha, ['modalidad', 'coordinador_id']) as $campo) {
                $valoresFicha[$campo] = ['antes' => $proyecto->getRawOriginal($campo), 'despues' => $proyecto->getAttributes()[$campo]];
            }
            $proyecto->forceFill(['version' => $anterior + 1])->save();

            (new VersionProyecto)->forceFill([
                'proyecto_id' => $proyecto->id,
                'version' => $proyecto->version,
                'nombre' => $operacion->nombre,
                'objetivo' => $operacion->objetivo,
                'alcance' => $proyecto->alcance,
                'modalidad' => $proyecto->modalidad,
                'justificacion_mixta' => $proyecto->justificacion_mixta,
                'coordinador_id' => $proyecto->coordinador_id,
                'fecha_inicio' => $operacion->getRawOriginal('fecha_inicio'),
                'fecha_limite' => $operacion->getRawOriginal('fecha_limite'),
                'motivo' => $motivo ?: null,
                'registrada_por_id' => $actor->id,
            ])->save();

            $valores = $valoresFicha + ['version' => ['antes' => $anterior, 'despues' => $proyecto->version]];
            foreach (array_intersect($cambiosOrden, ['fecha_inicio', 'fecha_limite']) as $campo) {
                $valores[$campo] = ['antes' => $fechasAnteriores[$campo], 'despues' => $operacion->getRawOriginal($campo)];
            }
            $campos = [...$cambiosOrden, ...$cambiosFicha, 'version', ...($motivo ? ['motivo'] : [])];
            $this->auditoria->registrarProyecto('proyecto.actualizado', $proyecto, $actor, $campos, $valores);

            return $proyecto->setRelation('operacion', $operacion);
        });
    }

    /**
     * M8.3: el período de la orden debe seguir conteniendo los hitos vigentes, y la modalidad debe admitir la parte que
     * ejecuta cada entregable vigente (cambiar a interna con entregables externos exige retirarlos antes).
     */
    private function cronogramaCompatible(Proyecto $proyecto, array $datos, array $cambiosOrden, array $cambiosFicha): void
    {
        if (array_intersect($cambiosOrden, ['fecha_inicio', 'fecha_limite']) !== []) {
            $fuera = $proyecto->hitos()->where('estado', EstadoPlanificacion::Planificado->value)
                ->where(fn ($q) => $q->where('fecha_inicio', '<', $datos['fecha_inicio'])->orWhere('fecha_fin', '>', $datos['fecha_limite']))
                ->orderBy('orden')->pluck('codigo');
            if ($fuera->isNotEmpty()) {
                throw ValidationException::withMessages(['fecha_inicio' => 'El nuevo período dejaría fuera los hitos '.$fuera->join(', ').'. Ajusta primero sus fechas.']);
            }
        }
        if (in_array('modalidad', $cambiosFicha, true)) {
            $admitidos = array_map(fn (TipoEjecucion $t) => $t->value, TipoEjecucion::paraModalidad(ModalidadProyecto::from($datos['modalidad'])));
            $incompatibles = $proyecto->entregables()->where('estado', EstadoPlanificacion::Planificado->value)
                ->whereNotIn('tipo_ejecucion', $admitidos)->orderBy('codigo')->pluck('codigo');
            if ($incompatibles->isNotEmpty()) {
                throw ValidationException::withMessages(['modalidad' => 'La nueva modalidad no admite la parte que ejecuta los entregables '.$incompatibles->join(', ').'. Retíralos o cambia su tipo de ejecución antes.']);
            }
        }
    }
}
