<?php

namespace App\Actions\Proyectos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\Operacion;
use App\Models\Proyecto;
use App\Models\User;
use App\Models\VersionProyecto;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Fase 2: registra o corrige la justificación de la ejecución mixta (ProyectoPolicy::justificar, reevaluada sobre
 * filas bloqueadas). Publica la versión N+1 con la justificación y el resto de la ficha sin cambios, y audita quién la
 * modificó. No cambia estados, cronograma, contratos ni asignaciones: solo retira el requisito pendiente.
 */
class RegistrarJustificacionMixta
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    public function ejecutar(User $actor, Proyecto $proyecto, string $justificacion, int $version): Proyecto
    {
        return DB::transaction(function () use ($actor, $proyecto, $justificacion, $version) {
            // Mismo orden de bloqueo que ActualizarProyecto: operación → proyecto.
            $operacion = Operacion::query()->lockForUpdate()->findOrFail($proyecto->operacion_id);
            $proyecto = Proyecto::query()->lockForUpdate()->findOrFail($proyecto->getKey())->setRelation('operacion', $operacion);
            Gate::forUser($actor)->authorize('justificar', $proyecto);

            if ($version !== $proyecto->version) {
                throw ValidationException::withMessages(['justificacion_mixta' => ActualizarProyecto::OBSOLETO]);
            }
            $justificacion = trim($justificacion);
            if (mb_strlen($justificacion) < Proyecto::MINIMO_JUSTIFICACION) {
                throw ValidationException::withMessages(['justificacion_mixta' => 'Explica la ejecución mixta con al menos '
                    .Proyecto::MINIMO_JUSTIFICACION.' caracteres: qué hará el personal de la organización y qué el proveedor externo.']);
            }
            if ($justificacion === $proyecto->justificacion_mixta) {
                return $proyecto;
            }

            $anterior = $proyecto->version;
            $habia = $proyecto->justificacion_mixta !== null;
            $proyecto->forceFill(['justificacion_mixta' => $justificacion, 'version' => $anterior + 1])->save();

            (new VersionProyecto)->forceFill([
                'proyecto_id' => $proyecto->id,
                'version' => $proyecto->version,
                'nombre' => $operacion->nombre,
                'objetivo' => $operacion->objetivo,
                'alcance' => $proyecto->alcance,
                'modalidad' => $proyecto->modalidad,
                'justificacion_mixta' => $justificacion,
                'coordinador_id' => $proyecto->coordinador_id,
                'fecha_inicio' => $operacion->getRawOriginal('fecha_inicio'),
                'fecha_limite' => $operacion->getRawOriginal('fecha_limite'),
                'motivo' => $habia ? 'Corrección de la justificación de la ejecución mixta.' : 'Registro de la justificación de la ejecución mixta.',
                'registrada_por_id' => $actor->id,
            ])->save();

            $this->auditoria->registrarProyecto('proyecto.justificacion_mixta', $proyecto, $actor, ['justificacion_mixta', 'version'],
                ['version' => ['antes' => $anterior, 'despues' => $proyecto->version]]);

            return $proyecto->setRelation('operacion', $operacion);
        });
    }
}
