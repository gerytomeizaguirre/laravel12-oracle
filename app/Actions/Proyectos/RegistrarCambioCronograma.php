<?php

namespace App\Actions\Proyectos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\AsignacionEjecutor;
use App\Models\EntregableProyecto;
use App\Models\HistorialCronograma;
use App\Models\HitoProyecto;
use App\Models\Operacion;
use App\Models\Proyecto;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * M8.3: piezas comunes del cronograma. Bloqueo en orden fijo operación → proyecto (el mismo de ActualizarProyecto y
 * CambiarEstadoOperacion) y reautorización sobre filas bloqueadas; instantánea inmutable y auditoría de cada cambio.
 */
class RegistrarCambioCronograma
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    /** Debe llamarse dentro de una transacción. Devuelve el proyecto bloqueado con su orden. */
    public function bloquear(User $actor, int $proyectoId): Proyecto
    {
        $operacionId = Proyecto::query()->whereKey($proyectoId)->value('operacion_id');
        $operacion = Operacion::query()->lockForUpdate()->findOrFail($operacionId);
        $proyecto = Proyecto::query()->lockForUpdate()->findOrFail($proyectoId)->setRelation('operacion', $operacion);
        Gate::forUser($actor)->authorize('planificar', $proyecto);

        return $proyecto;
    }

    public function registrar(string $accion, HitoProyecto|EntregableProyecto|AsignacionEjecutor $ficha, User $actor,
        int $version, ?string $motivo, array $campos): void
    {
        [$entidad, $datos] = match (true) {
            $ficha instanceof HitoProyecto => ['hito', $ficha->only(['codigo', 'nombre', 'descripcion', 'resultado_esperado', 'orden', 'estado'])
                + ['fecha_inicio' => $ficha->getAttributes()['fecha_inicio'], 'fecha_fin' => $ficha->getAttributes()['fecha_fin']]],
            $ficha instanceof EntregableProyecto => ['entregable', $ficha->only(['codigo', 'hito_id', 'nombre', 'descripcion', 'criterio_aceptacion',
                'tipo_ejecucion', 'actividad_id', 'estado']) + ['fecha_comprometida' => $ficha->getAttributes()['fecha_comprometida']]],
            default => ['asignacion_ejecutor', $ficha->only(['entregable_id', 'tipo', 'usuario_id', 'proveedor_id', 'contrato_id',
                'responsabilidad', 'activa']) + ['fecha_inicio' => $ficha->getAttributes()['fecha_inicio'] ?? null,
                    'fecha_fin' => $ficha->getAttributes()['fecha_fin'] ?? null]],
        };
        $datos = array_map(fn ($valor) => $valor instanceof \BackedEnum ? $valor->value : $valor, $datos);

        (new HistorialCronograma)->forceFill([
            'proyecto_id' => $ficha->proyecto_id, 'entidad' => $entidad, 'entidad_id' => $ficha->id, 'version' => $version,
            'accion' => explode('.', $accion)[1], 'datos' => $datos, 'motivo' => $motivo,
            'registrada_por_id' => $actor->id, 'created_at' => now(),
        ])->save();

        $valores = ['proyecto_id' => $ficha->proyecto_id, 'version' => $version];
        if ($ficha instanceof AsignacionEjecutor) {
            $valores += array_filter(['entregable_id' => $ficha->entregable_id, 'tipo' => $datos['tipo'], 'usuario_id' => $ficha->usuario_id,
                'proveedor_id' => $ficha->proveedor_id, 'contrato_id' => $ficha->contrato_id, 'activa' => $ficha->activa], fn ($v) => $v !== null);
        }
        $this->auditoria->registrarCronograma($accion, $entidad, $ficha->id, $actor, $campos, $valores);
    }
}
