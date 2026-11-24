<?php

namespace App\Actions\Actividades;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoActividad;
use App\Enums\EstadoTarea;
use App\Models\Actividad;
use App\Models\Operacion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class CrearActividad
{
    public function __construct(
        private RegistrarAuditoria $auditoria,
        private ValidarAsignacionActividad $validar,
    ) {}

    /**
     * @param  array{nombre: string, descripcion: string, responsable_id: int, prioridad: string, fecha_inicio: string, fecha_limite: string}  $datos
     * @param  list<string>  $tareas  títulos de la lista inicial; heredan las fechas de la actividad
     */
    public function ejecutar(User $actor, int $operacionId, array $datos, array $tareas = []): Actividad
    {
        return DB::transaction(function () use ($actor, $operacionId, $datos, $tareas) {
            $operacion = Operacion::query()->lockForUpdate()->findOrFail($operacionId);
            // Una operación ajena, terminal o en revisión no admite actividades, aunque se conozca su ID.
            Gate::forUser($actor)->authorize('create', [Actividad::class, $operacion]);

            $this->validar->responsable($operacion, $datos['responsable_id']);
            $this->validar->fechasEnOperacion($operacion, $datos['fecha_inicio'], $datos['fecha_limite']);

            $actividad = (new Actividad)->forceFill([
                'operacion_id' => $operacion->id,
                'nombre' => $datos['nombre'],
                'descripcion' => $datos['descripcion'],
                'responsable_id' => $datos['responsable_id'],
                'prioridad' => $datos['prioridad'],
                'estado' => EstadoActividad::Pendiente,
                'avance_manual' => 0,
                'fecha_inicio' => $datos['fecha_inicio'],
                'fecha_limite' => $datos['fecha_limite'],
                'creado_por_id' => $actor->id,
            ]);
            $actividad->save();
            $actividad->forceFill(['codigo' => sprintf('ACT-%d-%05d', now(Operacion::ZONA)->year, $actividad->id)])->save();

            $actividad->transiciones()->forceCreate([
                'estado_anterior' => null,
                'estado_nuevo' => EstadoActividad::Pendiente,
                'user_id' => $actor->id,
            ]);

            foreach (array_values($tareas) as $indice => $titulo) {
                $actividad->tareas()->forceCreate([
                    'titulo' => $titulo,
                    'orden' => $indice + 1,
                    'estado' => EstadoTarea::Pendiente,
                    'fecha_inicio' => $datos['fecha_inicio'],
                    'fecha_limite' => $datos['fecha_limite'],
                    'creado_por_id' => $actor->id,
                ]);
            }

            $valores = ['tareas' => ['antes' => null, 'despues' => count($tareas)]];
            foreach (['codigo', 'operacion_id', 'responsable_id', 'prioridad', 'fecha_inicio', 'fecha_limite', 'estado'] as $campo) {
                $valores[$campo] = ['antes' => null, 'despues' => $actividad->getAttributes()[$campo]];
            }
            $this->auditoria->registrarActividad('actividad.creada', $actividad, $actor,
                ['codigo', 'operacion_id', 'nombre', 'descripcion', 'responsable_id', 'prioridad', 'fecha_inicio', 'fecha_limite', 'estado', 'tareas'], $valores);

            return $actividad;
        });
    }
}
