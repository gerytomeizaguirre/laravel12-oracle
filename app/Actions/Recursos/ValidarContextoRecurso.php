<?php

namespace App\Actions\Recursos;

use App\Models\Activo;
use App\Models\Proceso;
use App\Models\Recurso;
use App\Models\Subarea;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * M9.1: contexto organizativo del recurso: área custodio → proceso opcional del área → subárea opcional del
 * proceso → activo individual M3 opcional del mismo proceso y subárea (como ResolverContextoOperacion).
 *
 * - Un ID inexistente y uno ajeno producen el mismo mensaje (no se enumeran registros de otros alcances).
 * - Solo se exigen estado activo y acceso para valores nuevos: conservar un proceso, subárea o activo que
 *   después se inactivó no impide editar otros campos del recurso.
 * - Un activo con subárea fija esa subárea; si se indicó otra (o ninguna, teniéndola el activo), se toma la
 *   del activo o se rechaza la discrepancia.
 * - La base impone además las claves compuestas (subárea/activo del proceso) y la unicidad del activo.
 * - Bloqueos en el orden global de M3: activo → proceso → subárea. Al editar, ActualizarRecurso ya bloqueó el
 *   activo antes que el recurso (activo → recurso → proceso → subárea); aquí el activo se vuelve a leer con bloqueo.
 *
 * @return array{area_id: int, proceso_id: ?int, subarea_id: ?int, activo_id: ?int}
 */
class ValidarContextoRecurso
{
    public function __construct(private ValidarAreaRecurso $areas) {}

    public function ejecutar(User $actor, int $areaId, ?int $procesoId, ?int $subareaId, ?int $activoId, ?Recurso $actual = null): array
    {
        $anterior = [
            'area_id' => $actual === null ? null : (int) $actual->getRawOriginal('area_id'),
            'proceso_id' => self::id($actual?->getRawOriginal('proceso_id')),
            'subarea_id' => self::id($actual?->getRawOriginal('subarea_id')),
            'activo_id' => self::id($actual?->getRawOriginal('activo_id')),
        ];
        if ($anterior['area_id'] !== $areaId) {
            $this->areas->custodiable($actor, $areaId);
        }

        if ($procesoId === null) {
            if ($subareaId !== null || $activoId !== null) {
                throw ValidationException::withMessages(['proceso_id' => 'Selecciona el proceso antes de indicar una subárea o un activo.']);
            }

            return ['area_id' => $areaId, 'proceso_id' => null, 'subarea_id' => null, 'activo_id' => null];
        }

        $activo = $activoId === null ? null : Activo::query()->lockForUpdate()->find($activoId);
        $proceso = Proceso::query()->lockForUpdate()->find($procesoId);
        $conservaProceso = $anterior['proceso_id'] === $procesoId;
        if (! $proceso || (! $conservaProceso && ! Proceso::query()->whereKey($procesoId)->seleccionablesPara($actor)->exists())) {
            throw ValidationException::withMessages(['proceso_id' => 'Selecciona uno de los procesos activos a los que tienes acceso.']);
        }
        $cambiaContexto = ! $conservaProceso || $anterior['area_id'] !== $areaId;
        if ($cambiaContexto && ($proceso->area_id === null || (int) $proceso->area_id !== $areaId)) {
            throw ValidationException::withMessages(['proceso_id' => 'El proceso debe pertenecer al área custodio del recurso.']);
        }

        if ($activoId !== null) {
            if (! $activo || (int) $activo->proceso_id !== $procesoId) {
                throw ValidationException::withMessages(['activo_id' => 'El activo seleccionado no pertenece al proceso del recurso.']);
            }
            $conservaActivo = $conservaProceso && $anterior['activo_id'] === $activoId;
            if (! $conservaActivo && ! $activo->activo) {
                throw ValidationException::withMessages(['activo_id' => 'Selecciona un activo habilitado del proceso.']);
            }
            $ocupado = Recurso::query()->where('activo_id', $activoId)
                ->when($actual !== null, fn ($q) => $q->whereKeyNot($actual->getKey()))->exists();
            if ($ocupado) {
                throw ValidationException::withMessages(['activo_id' => 'Ese activo ya está representado por otro recurso.']);
            }
            $subareaDelActivo = self::id($activo->subarea_id);
            if ($subareaId !== null && $subareaId !== $subareaDelActivo) {
                throw ValidationException::withMessages(['activo_id' => 'El activo seleccionado no pertenece a la subárea indicada.']);
            }
            $subareaId = $subareaDelActivo;
        }

        if ($subareaId !== null) {
            $subarea = Subarea::query()->lockForUpdate()->find($subareaId);
            if (! $subarea || (int) $subarea->proceso_id !== $procesoId) {
                throw ValidationException::withMessages(['subarea_id' => 'La subárea seleccionada no pertenece al proceso del recurso.']);
            }
            $conservaSubarea = $conservaProceso && $anterior['subarea_id'] === $subareaId;
            if (! $conservaSubarea && ! $subarea->activo) {
                throw ValidationException::withMessages(['subarea_id' => 'Selecciona una subárea activa del proceso, o deja el recurso sin subárea.']);
            }
        }

        return ['area_id' => $areaId, 'proceso_id' => $procesoId, 'subarea_id' => $subareaId, 'activo_id' => $activoId];
    }

    private static function id(mixed $valor): ?int
    {
        return $valor === null ? null : (int) $valor;
    }
}
