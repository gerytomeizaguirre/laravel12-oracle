<?php

namespace App\Actions\Actividades;

use App\Models\CatalogoActividad;
use App\Models\Operacion;
use App\Models\User;
use App\Queries\Catalogo\ActividadesAplicables;
use Illuminate\Validation\ValidationException;

/**
 * M5.1: fija la plantilla del catálogo y su versión VIGENTE para una actividad que se crea en una orden.
 *
 * - La orden debe tener proceso, y la plantilla debe ser aplicable a su contexto (ActividadesAplicables:
 *   activa, con reglas vigentes acumuladas y al alcance del actor).
 * - La versión la decide el servidor (la actual al crear), nunca el formulario. Como las versiones son
 *   inmutables, editar después la plantilla publica otra versión y no altera esta actividad.
 * - Se bloquea la plantilla para serializar con la publicación de una versión nueva (GuardarPlantilla).
 * - Debe ejecutarse dentro de la transacción que ya bloqueó la orden.
 *
 * @return array{catalogo_actividad_id: int, version_catalogo_actividad_id: int}
 */
class ResolverPlantillaActividad
{
    public function __construct(private ActividadesAplicables $aplicables) {}

    public function ejecutar(User $actor, Operacion $operacion, int $plantillaId): array
    {
        if ($operacion->proceso_id === null) {
            throw ValidationException::withMessages(['catalogo_actividad_id' => 'Asocia la orden a un proceso antes de elegir una actividad del catálogo.']);
        }
        $operacion->loadMissing(['proceso', 'subarea', 'activo']);

        $plantilla = CatalogoActividad::query()->lockForUpdate()->find($plantillaId);
        $aplicable = $plantilla && $this->aplicables
            ->seleccionables($actor, $operacion->proceso, $operacion->subarea, $operacion->activo)
            ->whereKey($plantilla->id)->exists();
        if (! $aplicable) {
            throw ValidationException::withMessages(['catalogo_actividad_id' => 'Selecciona una actividad del catálogo aplicable al proceso, la subárea y el activo de la orden.']);
        }
        $version = $plantilla->versiones()->reorder()->orderByDesc('numero')->first(['id', 'catalogo_actividad_id']);

        return ['catalogo_actividad_id' => $plantilla->id, 'version_catalogo_actividad_id' => $version->id];
    }
}
