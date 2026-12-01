<?php

namespace App\Actions\Operaciones;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Actions\Seguridad\RegistrarEnvioUnico;
use App\Enums\EstadoOperacion;
use App\Models\Operacion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class CrearOperacion
{
    public function __construct(
        private RegistrarAuditoria $auditoria,
        private VerificarResponsablesOperacion $responsables,
        private CambiarEstadoOperacion $cambiarEstado,
        private ResolverContextoOperacion $contexto,
        private RegistrarEnvioUnico $envio,
    ) {}

    /**
     * Con $token (M5.2), un reenvío del mismo formulario devuelve la orden ya creada sin duplicarla
     * (`wasRecentlyCreated` = false).
     *
     * @param  array{nombre: string, objetivo: string, descripcion: ?string, area_id: int, supervisor_id: int, prioridad: string, fecha_inicio: string, fecha_limite: string, proceso_id?: ?int, subarea_id?: ?int, activo_id?: ?int}  $datos
     */
    public function ejecutar(User $actor, array $datos, bool $planificar = false, ?string $token = null): Operacion
    {
        return $this->envio->ejecutar(Operacion::class, $actor, $token, fn () => $this->crear($actor, $datos, $planificar, $token));
    }

    private function crear(User $actor, array $datos, bool $planificar, ?string $token): Operacion
    {
        return DB::transaction(function () use ($actor, $datos, $planificar, $token) {
            // B-30: la acción revalida la facultad (cuenta activa, rol y permiso) además del área a cargo, también si se
            // invoca directamente o desde CrearProyecto y RegistrarMantenimientoCorrectivo.
            Gate::forUser($actor)->authorize('create', Operacion::class);
            $this->responsables->verificar($actor, $datos['area_id'], $datos['supervisor_id']);
            // M5.1: contexto opcional (las órdenes sin proceso siguen siendo válidas, como las anteriores).
            $contexto = $this->contexto->ejecutar($actor, $datos['proceso_id'] ?? null, $datos['subarea_id'] ?? null, $datos['activo_id'] ?? null);
            // M5.2: el supervisor a cargo debe poder consultar la orden de ese proceso.
            $this->responsables->supervisorDelProceso($datos['supervisor_id'], $contexto['proceso_id']);

            $operacion = (new Operacion)->forceFill($contexto + [
                'token_envio' => $token,
                'nombre' => $datos['nombre'],
                'objetivo' => $datos['objetivo'],
                'descripcion' => $datos['descripcion'],
                'area_id' => $datos['area_id'],
                'supervisor_id' => $datos['supervisor_id'],
                'prioridad' => $datos['prioridad'],
                'fecha_inicio' => $datos['fecha_inicio'],
                'fecha_limite' => $datos['fecha_limite'],
                'estado' => EstadoOperacion::Borrador,
                'creado_por_id' => $actor->id,
            ]);
            $operacion->save();

            // Código derivado del identificador: único sin contar registros ni depender de concurrencia.
            $operacion->forceFill(['codigo' => sprintf('OP-%d-%05d', now(Operacion::ZONA)->year, $operacion->id)])->save();

            $operacion->transiciones()->forceCreate([
                'estado_anterior' => null,
                'estado_nuevo' => EstadoOperacion::Borrador,
                'user_id' => $actor->id,
            ]);

            $campos = ['codigo', 'nombre', 'objetivo', 'descripcion', 'area_id', 'supervisor_id', 'prioridad', 'fecha_inicio', 'fecha_limite', 'estado'];
            // Solo IDs del contexto efectivamente asignado (sin nombres); una orden sin contexto se audita como antes.
            $asignados = array_keys(array_filter($contexto, fn ($id) => $id !== null));
            $valores = [];
            foreach (['codigo', 'area_id', 'supervisor_id', 'prioridad', 'fecha_inicio', 'fecha_limite', 'estado', ...$asignados] as $campo) {
                $valores[$campo] = ['antes' => null, 'despues' => $operacion->getAttributes()[$campo]];
            }
            $this->auditoria->registrarOperacion('operacion.creada', $operacion, $actor, [...$campos, ...$asignados], $valores);

            return $planificar
                ? $this->cambiarEstado->ejecutar($actor, $operacion, EstadoOperacion::Planificada)
                : $operacion;
        });
    }
}
