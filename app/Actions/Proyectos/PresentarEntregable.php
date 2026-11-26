<?php

namespace App\Actions\Proyectos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoAutorizacion;
use App\Enums\EstadoRecepcionEntregable;
use App\Enums\TipoEjecucion;
use App\Models\AsignacionEjecutor;
use App\Models\EntregableProyecto;
use App\Models\Operacion;
use App\Models\PresentacionEntregable;
use App\Models\Proyecto;
use App\Models\User;
use App\Queries\Operaciones\AutorizacionOrden;
use App\Queries\Proyectos\CondicionesEjecutorEntregable;
use App\Queries\Proyectos\ConformidadEntregablesProyecto;
use App\Support\ArchivosPrivados;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * M8.4 (RF-069): presenta un entregable para verificación independiente.
 *
 * - Orden central en ejecución con autorización técnica vigente; entregable e hito vigentes; sin presentación previa
 *   o con la última devuelta (una corrección es una presentación nueva; nunca se sobrescribe la anterior).
 * - Interna: el ejecutor es el propio usuario (asignación activa o actividad M5 a su cargo).
 * - Externa: un registrador institucional deja constancia de la entrega del proveedor de una asignación externa activa;
 *   se guardan por separado proveedor, contrato, personal declarado y registrador (que no pasa a ser ejecutor).
 * - Resultado y al menos una evidencia privada; condiciones de vigencia guardadas como instantánea.
 * - Idempotente por token, revalidando permisos de quien reenvía; el token de otro entregable o registrador se rechaza.
 *   Los archivos se escriben antes de la transacción y se borran si esta falla.
 */
class PresentarEntregable
{
    public function __construct(
        private AutorizacionOrden $autorizacion,
        private RegistrarAuditoria $auditoria,
        private CondicionesEjecutorEntregable $condiciones,
        private ConformidadEntregablesProyecto $conformidad,
    ) {}

    /** @param array{version: int|string, token_envio: string, asignacion_id?: int|string|null, personal_declarado?: ?string, resultado: string, observaciones?: ?string, archivos: list<UploadedFile>} $datos */
    public function ejecutar(User $actor, EntregableProyecto $entregable, array $datos): PresentacionEntregable
    {
        Gate::forUser($actor)->authorize('presentar', $entregable);
        if ($previa = $this->previa($actor, $entregable, $datos['token_envio'])) {
            return $previa;
        }
        $guardados = [];
        try {
            foreach ($datos['archivos'] as $indice => $archivo) {
                $guardados[] = ArchivosPrivados::guardar($archivo, 'entregables/'.$entregable->id, "archivos.{$indice}");
            }

            return DB::transaction(function () use ($actor, $entregable, $datos, $guardados) {
                $orden = Operacion::query()->lockForUpdate()->findOrFail($entregable->proyecto->operacion_id);
                Proyecto::query()->lockForUpdate()->findOrFail($entregable->proyecto_id);
                $entregable = EntregableProyecto::query()->where('proyecto_id', $entregable->proyecto_id)->lockForUpdate()->findOrFail($entregable->id);
                $entregable->load(['hito', 'proyecto.operacion', 'actividad', 'presentaciones' => fn ($q) => $q->orderByDesc('numero')->with('decision')]);
                Gate::forUser($actor)->authorize('presentar', $entregable);
                if ($entregable->version !== (int) $datos['version']) {
                    throw ValidationException::withMessages(['version' => 'El entregable cambió desde que abriste la ficha. Actualízala antes de presentar.']);
                }
                // Autorización técnica aprobada sobre el alcance vigente. La exención de órdenes anteriores al control M5.3
                // (SinControl) no se aplica: toda orden de proyecto nace en borrador y pasa por la autorización.
                if ($this->autorizacion->estado($orden) !== EstadoAutorizacion::Aprobada) {
                    throw ValidationException::withMessages(['presentacion' => $this->autorizacion->impedimentoParaContinuar($orden, null)
                        ?? 'la orden central no tiene una autorización técnica aprobada sobre su alcance vigente.']);
                }
                $estado = $this->conformidad->estado($entregable);
                if (! in_array($estado, [EstadoRecepcionEntregable::Pendiente, EstadoRecepcionEntregable::Devuelto], true)) {
                    throw ValidationException::withMessages(['presentacion' => $estado === EstadoRecepcionEntregable::Conforme
                        ? 'El entregable ya es conforme: su historial no se reabre desde aquí.'
                        : 'La presentación anterior sigue pendiente de verificación.']);
                }
                [$asignacion, $ejecutor] = $this->ejecutor($actor, $entregable, $datos);
                $evaluacion = $this->condiciones->evaluar('presentacion', $entregable, $orden, $asignacion, $ejecutor);
                if ($evaluacion['impedimento'] !== null) {
                    throw ValidationException::withMessages(['asignacion_id' => $evaluacion['impedimento']]);
                }
                $externa = $entregable->tipo_ejecucion === TipoEjecucion::Externa;
                $presentacion = new PresentacionEntregable;
                $presentacion->forceFill([
                    'proyecto_id' => $entregable->proyecto_id, 'entregable_id' => $entregable->id, 'token_envio' => $datos['token_envio'],
                    'numero' => (int) $entregable->presentaciones->max('numero') + 1, 'entregable_version' => $entregable->version,
                    'criterio_hash' => CondicionesEjecutorEntregable::huellaCriterio($entregable), 'tipo_ejecucion' => $entregable->tipo_ejecucion,
                    'asignacion_id' => $asignacion?->id, 'ejecutor_usuario_id' => $ejecutor?->id,
                    'proveedor_id' => $externa ? $asignacion->proveedor_id : null, 'contrato_id' => $externa ? $asignacion->contrato_id : null,
                    'contrato_version' => $externa ? $asignacion->contrato->version : null,
                    'personal_declarado' => $externa ? trim((string) $datos['personal_declarado']) : null,
                    'resultado' => trim($datos['resultado']), 'observaciones' => filled($datos['observaciones'] ?? null) ? trim($datos['observaciones']) : null,
                    'condiciones' => $evaluacion['condiciones'], 'registrada_por_id' => $actor->id, 'created_at' => now(),
                ])->save();
                foreach ($guardados as $archivo) {
                    $presentacion->evidencias()->forceCreate($archivo + ['registrada_por_id' => $actor->id, 'created_at' => now()]);
                }
                $this->auditoria->registrarCronograma('entregable.presentado', 'entregable', $entregable->id, $actor, ['presentacion'],
                    ['proyecto_id' => $entregable->proyecto_id, 'presentacion_id' => $presentacion->id]);

                return $presentacion;
            });
        } catch (Throwable $error) {
            ArchivosPrivados::eliminar(array_column($guardados, 'ruta'));
            if ($error instanceof UniqueConstraintViolationException) {
                if ($previa = $this->previa($actor, $entregable, $datos['token_envio'])) {
                    return $previa;
                }
                throw ValidationException::withMessages(['presentacion' => 'Se registró otra presentación de este entregable al mismo tiempo. Actualiza la ficha.']);
            }
            throw $error;
        }
    }

    /** @return array{0: ?AsignacionEjecutor, 1: ?User} */
    private function ejecutor(User $actor, EntregableProyecto $entregable, array $datos): array
    {
        if ($entregable->tipo_ejecucion === TipoEjecucion::Interna) {
            // El ejecutor interno es quien presenta: su asignación activa, si la tiene; si no, la actividad M5 a su cargo.
            $asignacion = AsignacionEjecutor::query()->where('entregable_id', $entregable->id)->where('activa', true)
                ->where('usuario_id', $actor->id)->lockForUpdate()->first();

            return [$asignacion, $actor];
        }
        $asignacion = filled($datos['asignacion_id'] ?? null) ? AsignacionEjecutor::query()->where('entregable_id', $entregable->id)
            ->with(['contrato', 'proveedor'])->lockForUpdate()->find($datos['asignacion_id']) : null;

        return [$asignacion, null];
    }

    private function previa(User $actor, EntregableProyecto $entregable, string $token): ?PresentacionEntregable
    {
        $previa = PresentacionEntregable::query()->where('token_envio', $token)->first();
        if ($previa === null) {
            return null;
        }
        if ((int) $previa->entregable_id !== (int) $entregable->id || (int) $previa->registrada_por_id !== $actor->id) {
            throw ValidationException::withMessages(['token_envio' => 'El formulario corresponde a otro entregable o a otra persona. Vuelve a abrir la ficha.']);
        }
        $previa->wasRecentlyCreated = false;

        return $previa;
    }
}
