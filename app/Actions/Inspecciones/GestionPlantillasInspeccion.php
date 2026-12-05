<?php

namespace App\Actions\Inspecciones;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\TipoPreguntaInspeccion;
use App\Models\PlantillaInspeccion;
use App\Models\PreguntaInspeccion;
use App\Models\User;
use App\Models\VersionPlantillaInspeccion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Fase 5 (mejora 2): alta y versionado de plantillas de inspección. Editar publica la versión N+1 a partir de la
 * versión vista (`version_base`); las inspecciones ya registradas conservan la versión con la que se hicieron.
 */
class GestionPlantillasInspeccion
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    public function crear(User $actor, array $datos): PlantillaInspeccion
    {
        return DB::transaction(function () use ($actor, $datos) {
            Gate::forUser($actor)->authorize('create', PlantillaInspeccion::class);
            $plantilla = (new PlantillaInspeccion)->forceFill([
                'codigo' => $datos['codigo'], 'tipo_activo_id' => $datos['tipo_activo_id'] ?? null,
                'activa' => true, 'version_actual' => 1, 'creado_por_id' => $actor->id,
            ]);
            $plantilla->save();
            $version = $this->publicar($actor, $plantilla, 1, null, $datos);
            $this->auditoria->registrarInspeccion('plantilla_inspeccion.creada', 'plantilla_inspeccion', $plantilla->id, $actor,
                ['codigo', 'nombre', 'tipo_activo_id', 'version', 'preguntas'],
                ['codigo' => $plantilla->codigo, 'tipo_activo_id' => $plantilla->tipo_activo_id, 'activa' => true,
                    'version' => 1, 'version_plantilla_id' => $version->id, 'preguntas' => count($datos['preguntas'])]);

            return $plantilla;
        });
    }

    public function publicarVersion(User $actor, PlantillaInspeccion $plantilla, array $datos): VersionPlantillaInspeccion
    {
        return DB::transaction(function () use ($actor, $plantilla, $datos) {
            $plantilla = PlantillaInspeccion::query()->lockForUpdate()->findOrFail($plantilla->id);
            Gate::forUser($actor)->authorize('update', $plantilla);
            if ((int) $datos['version_base'] !== $plantilla->version_actual) {
                throw ValidationException::withMessages(['version_base' => "Otra persona publicó la versión {$plantilla->version_actual} mientras editabas. Revisa la versión vigente y vuelve a intentarlo."]);
            }
            $numero = $plantilla->version_actual + 1;
            $version = $this->publicar($actor, $plantilla, $numero, $plantilla->version_actual, $datos);
            $plantilla->forceFill(['version_actual' => $numero])->save();
            $this->auditoria->registrarInspeccion('plantilla_inspeccion.version_publicada', 'plantilla_inspeccion', $plantilla->id, $actor,
                ['nombre', 'version', 'preguntas'],
                ['version' => $numero, 'version_plantilla_id' => $version->id, 'preguntas' => count($datos['preguntas'])]);

            return $version;
        });
    }

    public function cambiarEstado(User $actor, PlantillaInspeccion $plantilla, bool $activa): void
    {
        DB::transaction(function () use ($actor, $plantilla, $activa) {
            $plantilla = PlantillaInspeccion::query()->lockForUpdate()->findOrFail($plantilla->id);
            Gate::forUser($actor)->authorize('update', $plantilla);
            if ($plantilla->activa === $activa) {
                return;
            }
            $plantilla->forceFill(['activa' => $activa])->save();
            $this->auditoria->registrarInspeccion($activa ? 'plantilla_inspeccion.activada' : 'plantilla_inspeccion.desactivada',
                'plantilla_inspeccion', $plantilla->id, $actor, ['activa'], ['activa' => $activa]);
        });
    }

    /**
     * Permiso de trabajo (D-36): la plantilla se exige, como inspección conforme vinculada, antes de iniciar los
     * mantenimientos de activos de su tipo. Solo para plantillas con tipo de activo.
     */
    public function cambiarPermisoTrabajo(User $actor, PlantillaInspeccion $plantilla, bool $permiso): void
    {
        DB::transaction(function () use ($actor, $plantilla, $permiso) {
            $plantilla = PlantillaInspeccion::query()->lockForUpdate()->findOrFail($plantilla->id);
            Gate::forUser($actor)->authorize('update', $plantilla);
            if ($permiso && $plantilla->tipo_activo_id === null) {
                throw ValidationException::withMessages(['permiso_trabajo' => 'Solo una plantilla de un tipo de activo puede ser permiso de trabajo.']);
            }
            if ($plantilla->permiso_trabajo === $permiso) {
                return;
            }
            $plantilla->forceFill(['permiso_trabajo' => $permiso])->save();
            $this->auditoria->registrarInspeccion($permiso ? 'plantilla_inspeccion.permiso_trabajo_activado' : 'plantilla_inspeccion.permiso_trabajo_retirado',
                'plantilla_inspeccion', $plantilla->id, $actor, ['permiso_trabajo'], ['permiso_trabajo' => $permiso]);
        });
    }

    private function publicar(User $actor, PlantillaInspeccion $plantilla, int $numero, ?int $base, array $datos): VersionPlantillaInspeccion
    {
        $version = (new VersionPlantillaInspeccion)->forceFill([
            'plantilla_inspeccion_id' => $plantilla->id, 'numero' => $numero, 'version_base' => $base,
            'nombre' => $datos['nombre'], 'instrucciones' => $datos['instrucciones'] ?? null, 'publicada_por_id' => $actor->id,
        ]);
        $version->save();
        foreach (array_values($datos['preguntas']) as $i => $fila) {
            $tipo = TipoPreguntaInspeccion::from($fila['tipo']);
            $esperado = $fila['valor_esperado'] ?? null;
            (new PreguntaInspeccion)->forceFill([
                'version_plantilla_inspeccion_id' => $version->id, 'orden' => $i + 1,
                'seccion' => filled($fila['seccion'] ?? null) ? trim($fila['seccion']) : null,
                'enunciado' => trim($fila['enunciado']), 'tipo' => $tipo,
                'valor_esperado' => $tipo === TipoPreguntaInspeccion::SiNo && $esperado !== null ? $esperado === 'si' : null,
                'unidad' => $tipo === TipoPreguntaInspeccion::Medicion ? trim((string) $fila['unidad']) : null,
                'minimo' => $tipo === TipoPreguntaInspeccion::Medicion && is_numeric($fila['minimo'] ?? null) ? $fila['minimo'] : null,
                'maximo' => $tipo === TipoPreguntaInspeccion::Medicion && is_numeric($fila['maximo'] ?? null) ? $fila['maximo'] : null,
                'obligatoria' => (bool) ($fila['obligatoria'] ?? false),
                'requiere_foto' => (bool) ($fila['requiere_foto'] ?? false),
            ])->save();
        }

        return $version;
    }
}
