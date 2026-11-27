<?php

namespace App\Actions\Actividades;

use App\Actions\Notificaciones\NotificarEvento;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Actions\Seguridad\RegistrarEnvioUnico;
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
        private ResolverPlantillaActividad $plantilla,
        private RegistrarEnvioUnico $envio,
        private NotificarEvento $notificar,
    ) {}

    /**
     * Con $token (M5.2), un reenvío del mismo formulario devuelve la actividad ya creada sin duplicarla
     * (`wasRecentlyCreated` = false).
     *
     * @param  array{nombre: string, descripcion: string, responsable_id: int, prioridad: string, fecha_inicio: string, fecha_limite: string, catalogo_actividad_id?: ?int}  $datos
     * @param  list<string>  $tareas  títulos de la lista inicial; heredan las fechas de la actividad
     */
    public function ejecutar(User $actor, int $operacionId, array $datos, array $tareas = [], ?string $token = null): Actividad
    {
        return $this->envio->ejecutar(Actividad::class, $actor, $token, fn () => $this->crear($actor, $operacionId, $datos, $tareas, $token));
    }

    private function crear(User $actor, int $operacionId, array $datos, array $tareas, ?string $token): Actividad
    {
        return DB::transaction(function () use ($actor, $operacionId, $datos, $tareas, $token) {
            $operacion = Operacion::query()->lockForUpdate()->findOrFail($operacionId);
            // Una operación ajena, terminal o en revisión no admite actividades, aunque se conozca su ID.
            Gate::forUser($actor)->authorize('create', [Actividad::class, $operacion]);

            $this->validar->responsable($operacion, $datos['responsable_id']);
            $this->validar->fechasEnOperacion($operacion, $datos['fecha_inicio'], $datos['fecha_limite']);
            // M5.1: plantilla opcional; sin ella la actividad es libre, como las anteriores.
            $catalogo = ($datos['catalogo_actividad_id'] ?? null) === null ? []
                : $this->plantilla->ejecutar($actor, $operacion, $datos['catalogo_actividad_id']);

            $actividad = (new Actividad)->forceFill($catalogo + [
                'token_envio' => $token,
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
            foreach (['codigo', 'operacion_id', 'responsable_id', 'prioridad', 'fecha_inicio', 'fecha_limite', 'estado', ...array_keys($catalogo)] as $campo) {
                $valores[$campo] = ['antes' => null, 'despues' => $actividad->getAttributes()[$campo]];
            }
            $this->auditoria->registrarActividad('actividad.creada', $actividad, $actor,
                ['codigo', 'operacion_id', 'nombre', 'descripcion', 'responsable_id', 'prioridad', 'fecha_inicio', 'fecha_limite', 'estado', 'tareas', ...array_keys($catalogo)], $valores);
            // M11.2: aviso al responsable asignado (si no es quien crea), después del commit.
            $this->notificar->despuesDelCommit('actividad.asignada', 'actividad', $actividad->id, 'creacion', [$actividad->responsable_id], $actor,
                "Se te asignó la actividad {$actividad->codigo}", 'Orden '.$operacion->codigo.' · '.mb_substr($actividad->nombre, 0, 120));

            return $actividad;
        });
    }
}
