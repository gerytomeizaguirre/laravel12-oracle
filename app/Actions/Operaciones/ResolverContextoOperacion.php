<?php

namespace App\Actions\Operaciones;

use App\Enums\EstadoOperacion;
use App\Models\Activo;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Subarea;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * M5.1: valida el contexto de una orden de trabajo (operación): proceso → subárea opcional → activo opcional.
 * Debe ejecutarse dentro de la transacción de quien guarda la orden.
 *
 * - Subárea y activo exigen proceso y deben pertenecer a él (también lo impone la base con claves compuestas).
 * - Un activo con subárea fija esa subárea: si no se indicó, se toma del activo; si se indicó otra, se rechaza.
 * - Lo que se asigna de nuevo debe estar vigente y, el proceso, al alcance del actor (asignación explícita;
 *   Administrador: todos). Lo que la orden ya tenía se conserva aunque luego se haya desactivado (historia).
 * - Un contexto ya fijado solo cambia en borrador y sin actividades vinculadas al catálogo; una orden anterior
 *   sin contexto puede recibirlo mientras no esté terminada.
 * - Los mensajes no revelan nombres de elementos fuera del alcance.
 *
 * Bloqueos (orden global de M3, como GuardarActivo): activo → proceso → subárea.
 *
 * @return array{proceso_id: ?int, subarea_id: ?int, activo_id: ?int}
 */
class ResolverContextoOperacion
{
    public function ejecutar(User $actor, ?int $procesoId, ?int $subareaId, ?int $activoId, ?Operacion $actual = null): array
    {
        $anterior = [
            'proceso_id' => $actual?->proceso_id === null ? null : (int) $actual->proceso_id,
            'subarea_id' => $actual?->subarea_id === null ? null : (int) $actual->subarea_id,
            'activo_id' => $actual?->activo_id === null ? null : (int) $actual->activo_id,
        ];

        if ($procesoId === null) {
            if ($subareaId !== null || $activoId !== null) {
                throw ValidationException::withMessages(['proceso_id' => 'Selecciona el proceso de la orden antes de indicar una subárea o un activo.']);
            }
            $this->exigirCambioPermitido($actual, $anterior, ['proceso_id' => null, 'subarea_id' => null, 'activo_id' => null]);

            return ['proceso_id' => null, 'subarea_id' => null, 'activo_id' => null];
        }

        $activo = $activoId === null ? null : Activo::query()->lockForUpdate()->find($activoId);
        $proceso = Proceso::query()->lockForUpdate()->find($procesoId);
        $conservaProceso = $anterior['proceso_id'] === $procesoId;
        if (! $proceso || (! $conservaProceso && ! Proceso::query()->seleccionablesPara($actor)->whereKey($procesoId)->exists())) {
            throw ValidationException::withMessages(['proceso_id' => 'Selecciona uno de los procesos activos a los que tienes acceso.']);
        }

        if ($activoId !== null) {
            if (! $activo || (int) $activo->proceso_id !== $procesoId) {
                throw ValidationException::withMessages(['activo_id' => 'El activo seleccionado no pertenece al proceso de la orden.']);
            }
            $conservaActivo = $conservaProceso && $anterior['activo_id'] === $activoId;
            // Habilitación administrativa, no estado técnico: un equipo averiado admite órdenes (correctivos).
            if (! $conservaActivo && ! $activo->activo) {
                throw ValidationException::withMessages(['activo_id' => 'Selecciona un activo habilitado del proceso.']);
            }
            $subareaDelActivo = $activo->subarea_id === null ? null : (int) $activo->subarea_id;
            if ($subareaId !== null && $subareaId !== $subareaDelActivo) {
                throw ValidationException::withMessages(['activo_id' => 'El activo seleccionado no pertenece a la subárea indicada.']);
            }
            $subareaId = $subareaDelActivo;
        }

        if ($subareaId !== null) {
            $subarea = Subarea::query()->lockForUpdate()->find($subareaId);
            if (! $subarea || (int) $subarea->proceso_id !== $procesoId) {
                throw ValidationException::withMessages(['subarea_id' => 'La subárea seleccionada no pertenece al proceso de la orden.']);
            }
            $conservaSubarea = $conservaProceso && $anterior['subarea_id'] === $subareaId;
            if (! $conservaSubarea && ! $subarea->activo) {
                throw ValidationException::withMessages(['subarea_id' => 'Selecciona una subárea activa del proceso, o deja la orden sin subárea.']);
            }
        }

        $nuevo = ['proceso_id' => $procesoId, 'subarea_id' => $subareaId, 'activo_id' => $activoId];
        $this->exigirCambioPermitido($actual, $anterior, $nuevo);

        return $nuevo;
    }

    private function exigirCambioPermitido(?Operacion $actual, array $anterior, array $nuevo): void
    {
        if (! $actual || $anterior === $nuevo || $anterior['proceso_id'] === null) {
            return;
        }
        if ($actual->estado !== EstadoOperacion::Borrador) {
            throw ValidationException::withMessages(['proceso_id' => 'El proceso, la subárea y el activo de la orden solo pueden cambiarse mientras está en borrador.']);
        }
        if ($actual->actividades()->whereNotNull('catalogo_actividad_id')->exists()) {
            throw ValidationException::withMessages(['proceso_id' => 'La orden tiene actividades del catálogo elegidas para su contexto actual; no puede cambiarse el proceso, la subárea ni el activo.']);
        }
    }
}
