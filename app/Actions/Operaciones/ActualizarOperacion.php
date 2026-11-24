<?php

namespace App\Actions\Operaciones;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoOperacion;
use App\Models\Operacion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ActualizarOperacion
{
    /** Cambios cuyo antes/después se audita: identificadores, prioridad y fechas; nunca textos libres. */
    private const CON_VALORES = ['area_id', 'supervisor_id', 'prioridad', 'fecha_inicio', 'fecha_limite'];

    public function __construct(
        private RegistrarAuditoria $auditoria,
        private VerificarResponsablesOperacion $responsables,
    ) {}

    /**
     * @param  array{nombre: string, objetivo: string, descripcion: ?string, area_id: ?int, supervisor_id: int, prioridad: string, fecha_inicio: string, fecha_limite: string}  $datos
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

            if ($areaId !== (int) $operacion->area_id || $datos['supervisor_id'] !== (int) $operacion->supervisor_id) {
                $this->responsables->verificar($actor, $areaId, $datos['supervisor_id']);
            }

            $operacion->forceFill([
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
}
