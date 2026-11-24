<?php

namespace App\Actions\Catalogo;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\NivelAplicacion;
use App\Models\Activo;
use App\Models\AplicacionCatalogo;
use App\Models\CatalogoActividad;
use App\Models\Proceso;
use App\Models\Subarea;
use App\Models\TipoActivo;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Agrega, retira o reactiva reglas de aplicabilidad de una plantilla. Nunca borra: retirar desactiva
 * la fila y reactivar reutiliza la misma, revalidando el estado actual de su destino.
 *
 * Bloqueos (orden común con F1.2): plantilla → activo → proceso → subárea → tipo → relación
 * proceso_tipo_activo → regla. GuardarActivo (activo → proceso → reglas) y CambiarAplicabilidad
 * (proceso → tipo → relación → reglas) bloquean las reglas al final, por lo que no hay ciclos.
 */
class GestionarAplicacion
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    public function agregar(User $actor, CatalogoActividad $plantilla, array $datos): AplicacionCatalogo
    {
        return DB::transaction(function () use ($actor, $plantilla, $datos) {
            $plantilla = $this->bloquearPlantilla($actor, $plantilla, true);
            $v = Validator::make($datos, ValidarPlantilla::reglasAplicacion(), ValidarPlantilla::mensajes())->validate();
            $nivel = NivelAplicacion::from($v['nivel']);
            $destino = $nivel->campo() ? (int) $v[$nivel->campo()] : null;
            $this->validarDestino($nivel, (int) $v['proceso_id'], $destino);

            $clave = AplicacionCatalogo::clave($nivel, (int) $v['proceso_id'], $destino);
            $existente = AplicacionCatalogo::query()->where('catalogo_actividad_id', $plantilla->id)->where('clave_alcance', $clave)
                ->lockForUpdate()->first();
            if ($existente?->activo) {
                throw ValidationException::withMessages(['estado' => 'Esta regla de aplicabilidad ya está configurada.']);
            }
            $aplicacion = $existente ?? new AplicacionCatalogo;
            $aplicacion->forceFill($existente ? ['activo' => true] : [
                'catalogo_actividad_id' => $plantilla->id, 'nivel' => $nivel, 'proceso_id' => (int) $v['proceso_id'],
                'subarea_id' => $nivel === NivelAplicacion::Subarea ? $destino : null,
                'tipo_activo_id' => $nivel === NivelAplicacion::TipoActivo ? $destino : null,
                'activo_id' => $nivel === NivelAplicacion::Activo ? $destino : null,
                'clave_alcance' => $clave, 'activo' => true, 'creado_por_id' => $actor->id,
            ])->save();
            $this->auditar($existente ? 'catalogo_actividad.aplicacion_reactivada' : 'catalogo_actividad.aplicacion_agregada',
                $actor, $plantilla, $aplicacion, $existente ? false : null);

            return $aplicacion;
        });
    }

    public function cambiarEstado(User $actor, CatalogoActividad $plantilla, AplicacionCatalogo $aplicacion, bool $activa): void
    {
        DB::transaction(function () use ($actor, $plantilla, $aplicacion, $activa) {
            $plantilla = $this->bloquearPlantilla($actor, $plantilla, $activa);
            // La identidad bloqueada serializa toda la gestión de sus reglas; la regla se bloquea al final.
            $leida = AplicacionCatalogo::query()->where('catalogo_actividad_id', $plantilla->id)->find($aplicacion->id);
            abort_if($leida === null, 404);
            if ($activa) {
                $this->validarDestino($leida->nivel, $leida->proceso_id,
                    $leida->subarea_id ?? $leida->tipo_activo_id ?? $leida->activo_id);
            }
            $aplicacion = AplicacionCatalogo::query()->lockForUpdate()->findOrFail($leida->id);
            if ($aplicacion->activo === $activa) {
                return;
            }
            $aplicacion->forceFill(['activo' => $activa])->save();
            $this->auditar($activa ? 'catalogo_actividad.aplicacion_reactivada' : 'catalogo_actividad.aplicacion_retirada',
                $actor, $plantilla, $aplicacion, ! $activa);
        });
    }

    private function bloquearPlantilla(User $actor, CatalogoActividad $plantilla, bool $exigeActiva): CatalogoActividad
    {
        Gate::forUser($actor)->authorize('update', $plantilla);
        $plantilla = CatalogoActividad::query()->lockForUpdate()->findOrFail($plantilla->id);
        if ($exigeActiva && ! $plantilla->activo) {
            throw ValidationException::withMessages(['estado' => 'Activa la plantilla antes de configurar o reactivar reglas de aplicabilidad.']);
        }

        return $plantilla;
    }

    /**
     * El destino debe pertenecer al proceso y estar vigente: procesos, subáreas, tipos y activos
     * inactivos no se ofrecen para nuevas configuraciones. Los IDs ajenos se rechazan aunque se manipulen.
     */
    private function validarDestino(NivelAplicacion $nivel, int $procesoId, ?int $destinoId): void
    {
        $activo = $nivel === NivelAplicacion::Activo ? Activo::query()->lockForUpdate()->find($destinoId) : null;
        $proceso = Proceso::query()->lockForUpdate()->find($procesoId);
        if (! $proceso || ! $proceso->activo) {
            throw ValidationException::withMessages(['proceso_id' => 'Selecciona un proceso activo.']);
        }

        if ($nivel === NivelAplicacion::Subarea) {
            $subarea = Subarea::query()->lockForUpdate()->find($destinoId);
            if (! $subarea || (int) $subarea->proceso_id !== (int) $proceso->id) {
                throw ValidationException::withMessages(['subarea_id' => 'La subárea seleccionada no pertenece al proceso elegido.']);
            }
            if (! $subarea->activo) {
                throw ValidationException::withMessages(['subarea_id' => 'Selecciona una subárea activa.']);
            }
        }

        if ($nivel === NivelAplicacion::TipoActivo) {
            $tipo = TipoActivo::query()->lockForUpdate()->find($destinoId);
            if (! $tipo || ! $tipo->activo) {
                throw ValidationException::withMessages(['tipo_activo_id' => 'Selecciona un tipo de activo activo.']);
            }
            // Respeta F1.2: el tipo debe estar habilitado en el proceso (lectura con bloqueo, no instantánea).
            $habilitado = (bool) DB::table('proceso_tipo_activo')->where('proceso_id', $proceso->id)
                ->where('tipo_activo_id', $tipo->id)->lockForUpdate()->value('activo');
            if (! $habilitado) {
                throw ValidationException::withMessages(['tipo_activo_id' => "El tipo {$tipo->codigo} no está habilitado para el proceso {$proceso->codigo}. Habilítalo antes desde la ficha del tipo."]);
            }
        }

        if ($nivel === NivelAplicacion::Activo) {
            if (! $activo || (int) $activo->proceso_id !== (int) $proceso->id) {
                throw ValidationException::withMessages(['activo_id' => 'El activo seleccionado no pertenece al proceso elegido.']);
            }
            if (! $activo->activo) {
                throw ValidationException::withMessages(['activo_id' => 'Selecciona un activo habilitado en el catálogo.']);
            }
            if ($activo->subarea_id && ! Subarea::query()->lockForUpdate()->whereKey($activo->subarea_id)->where('activo', true)->exists()) {
                throw ValidationException::withMessages(['activo_id' => 'La subárea del activo está inactiva.']);
            }
        }
    }

    private function auditar(string $accion, User $actor, CatalogoActividad $plantilla, AplicacionCatalogo $aplicacion, ?bool $antes): void
    {
        $this->auditoria->registrarCatalogo($accion, $plantilla, $actor, ['aplicabilidad'], [
            'aplicacion_id' => ['antes' => null, 'despues' => $aplicacion->id],
            'nivel' => ['antes' => null, 'despues' => $aplicacion->nivel->value],
            'proceso_id' => ['antes' => null, 'despues' => $aplicacion->proceso_id],
            'subarea_id' => ['antes' => null, 'despues' => $aplicacion->subarea_id],
            'tipo_activo_id' => ['antes' => null, 'despues' => $aplicacion->tipo_activo_id],
            'activo_id' => ['antes' => null, 'despues' => $aplicacion->activo_id],
            'aplicacion_activa' => ['antes' => $antes, 'despues' => $aplicacion->activo],
        ]);
    }
}
