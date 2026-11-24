<?php

namespace App\Actions\Operaciones;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoOperacion;
use App\Models\Operacion;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class CrearOperacion
{
    public function __construct(
        private RegistrarAuditoria $auditoria,
        private VerificarResponsablesOperacion $responsables,
        private CambiarEstadoOperacion $cambiarEstado,
    ) {}

    /**
     * @param  array{nombre: string, objetivo: string, descripcion: ?string, area_id: int, supervisor_id: int, prioridad: string, fecha_inicio: string, fecha_limite: string}  $datos
     */
    public function ejecutar(User $actor, array $datos, bool $planificar = false): Operacion
    {
        return DB::transaction(function () use ($actor, $datos, $planificar) {
            $this->responsables->verificar($actor, $datos['area_id'], $datos['supervisor_id']);

            $operacion = (new Operacion)->forceFill([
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

            $valores = [];
            foreach (['codigo', 'area_id', 'supervisor_id', 'prioridad', 'fecha_inicio', 'fecha_limite', 'estado'] as $campo) {
                $valores[$campo] = ['antes' => null, 'despues' => $operacion->getAttributes()[$campo]];
            }
            $this->auditoria->registrarOperacion('operacion.creada', $operacion, $actor,
                ['codigo', 'nombre', 'objetivo', 'descripcion', 'area_id', 'supervisor_id', 'prioridad', 'fecha_inicio', 'fecha_limite', 'estado'], $valores);

            return $planificar
                ? $this->cambiarEstado->ejecutar($actor, $operacion, EstadoOperacion::Planificada)
                : $operacion;
        });
    }
}
