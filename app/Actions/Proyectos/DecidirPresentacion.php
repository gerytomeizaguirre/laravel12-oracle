<?php

namespace App\Actions\Proyectos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoOperacion;
use App\Enums\ResultadoVerificacionEntregable;
use App\Models\DecisionEntregable;
use App\Models\EntregableProyecto;
use App\Models\Operacion;
use App\Models\PresentacionEntregable;
use App\Models\Proyecto;
use App\Models\User;
use App\Queries\Proyectos\CondicionesEjecutorEntregable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * M8.4 (RF-069): verificación independiente de la última presentación de un entregable.
 *
 * - Conforme: confirma el criterio de aceptación vigente y registra el resultado verificado.
 * - Devuelta: exige motivo y aspectos a corregir; la presentación y sus evidencias se conservan y se habilita una nueva.
 * - Una sola decisión por presentación (bloqueo + unique): dos decisiones simultáneas o contradictorias no prosperan.
 * - Separación de funciones en la Policy (revisor designado M5, sin participación en el entregable) y aquí, con filas
 *   bloqueadas: nunca quien registró o ejecutó esta presentación.
 * - Se guardan la versión, el criterio y las condiciones de vigencia comprobadas; la decisión es inmutable y nunca crea
 *   ni decide la recepción técnica global M5.
 */
class DecidirPresentacion
{
    public function __construct(private RegistrarAuditoria $auditoria, private CondicionesEjecutorEntregable $condiciones) {}

    /** @param array{version: int|string, decision: string, resultado?: ?string, motivo?: ?string, correcciones?: ?string} $datos */
    public function ejecutar(User $actor, EntregableProyecto $entregable, PresentacionEntregable $presentacion, array $datos): DecisionEntregable
    {
        Gate::forUser($actor)->authorize('verificar', $entregable);
        $decision = ResultadoVerificacionEntregable::from($datos['decision']);
        try {
            return DB::transaction(function () use ($actor, $entregable, $presentacion, $datos, $decision) {
                $orden = Operacion::query()->lockForUpdate()->findOrFail($entregable->proyecto->operacion_id);
                Proyecto::query()->lockForUpdate()->findOrFail($entregable->proyecto_id);
                $entregable = EntregableProyecto::query()->where('proyecto_id', $entregable->proyecto_id)->lockForUpdate()->findOrFail($entregable->id);
                $entregable->load(['hito', 'proyecto.operacion', 'actividad']);
                $presentacion = PresentacionEntregable::query()->where('entregable_id', $entregable->id)->lockForUpdate()->findOrFail($presentacion->id);
                Gate::forUser($actor)->authorize('verificar', $entregable);

                if ($orden->estado !== EstadoOperacion::EnEjecucion) {
                    throw ValidationException::withMessages(['verificacion' => 'La orden central ya no está en ejecución: no admite verificaciones de entregables.']);
                }
                if ($entregable->version !== (int) $datos['version']
                    || (int) PresentacionEntregable::query()->where('entregable_id', $entregable->id)->max('numero') !== $presentacion->numero
                    || $presentacion->decision()->exists()) {
                    throw ValidationException::withMessages(['verificacion' => "La presentación n.º {$presentacion->numero} ya fue resuelta o hay una más reciente. Actualiza la ficha."]);
                }
                if ($presentacion->entregable_version !== $entregable->version
                    || $presentacion->criterio_hash !== CondicionesEjecutorEntregable::huellaCriterio($entregable)) {
                    throw ValidationException::withMessages(['verificacion' => 'La presentación se hizo sobre otra versión o criterio de aceptación del entregable.']);
                }
                if ((int) $presentacion->registrada_por_id === $actor->id || (int) $presentacion->ejecutor_usuario_id === $actor->id) {
                    throw ValidationException::withMessages(['verificacion' => 'No puedes verificar una entrega que ejecutaste o registraste.']);
                }
                if (! $presentacion->evidencias()->exists()) {
                    throw ValidationException::withMessages(['verificacion' => 'La presentación no tiene evidencia privada que verificar.']);
                }
                $asignacion = $presentacion->asignacion()->with(['contrato', 'proveedor'])->first();
                $evaluacion = $this->condiciones->evaluar('verificacion', $entregable, $orden, $asignacion, $presentacion->ejecutor);
                if ($decision === ResultadoVerificacionEntregable::Conforme && $evaluacion['impedimento'] !== null) {
                    throw ValidationException::withMessages(['verificacion' => 'No puede declararse conforme: '.$evaluacion['impedimento']]);
                }

                $resuelta = new DecisionEntregable;
                $resuelta->forceFill([
                    'presentacion_id' => $presentacion->id, 'entregable_id' => $entregable->id, 'decision' => $decision,
                    'resultado' => $decision === ResultadoVerificacionEntregable::Conforme ? trim((string) $datos['resultado']) : null,
                    'motivo' => $decision === ResultadoVerificacionEntregable::Devuelta ? trim((string) $datos['motivo']) : null,
                    'correcciones' => $decision === ResultadoVerificacionEntregable::Devuelta ? trim((string) $datos['correcciones']) : null,
                    'entregable_version' => $entregable->version, 'criterio_hash' => $presentacion->criterio_hash,
                    'condiciones' => $evaluacion['condiciones'] + ['impedimento' => $evaluacion['impedimento']],
                    'verificada_por_id' => $actor->id, 'created_at' => now(),
                ])->save();
                $this->auditoria->registrarCronograma('entregable.verificado', 'entregable', $entregable->id, $actor, ['decision'],
                    ['proyecto_id' => $entregable->proyecto_id, 'presentacion_id' => $presentacion->id, 'decision_id' => $resuelta->id,
                        'decision' => $decision->value]);

                return $resuelta;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['verificacion' => 'La presentación fue resuelta al mismo tiempo por otra persona. Actualiza la ficha.']);
        }
    }
}
