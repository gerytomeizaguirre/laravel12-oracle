<?php

namespace Tests\Feature\Catalogo;

use App\Enums\NivelAplicacion;
use App\Models\AplicacionCatalogo;
use App\Models\CatalogoActividad;
use App\Models\Proceso;
use App\Models\User;
use App\Models\VersionCatalogoActividad;
use Tests\Feature\Activos\ContextoActivos;

/** Datos mínimos de M4 creados directamente (sin auditoría) para preparar escenarios. */
trait ContextoCatalogo
{
    use ContextoActivos;

    protected function admin(): User
    {
        return User::factory()->administrador()->create();
    }

    protected function datosPlantilla(array $cambios = []): array
    {
        return $cambios + [
            'codigo' => 'INSP-VIS', 'nombre' => 'Inspección visual', 'activo' => '1',
            'descripcion' => 'Descripción privada', 'objetivo' => 'Meta privada', 'indicaciones' => 'Indicación privada',
            'evidencia_requerida' => '1', 'evidencia_detalle' => 'Fotografía privada',
            'periodicidad' => 'tiempo', 'tiempo_intervalo' => '3', 'tiempo_unidad' => 'meses',
            'criterios' => [
                ['descripcion' => 'Ejecutar la prueba', 'obligatorio' => '1'],
                ['descripcion' => 'Indicar observaciones', 'obligatorio' => '0'],
            ],
        ];
    }

    /** Datos de edición a partir de la versión vigente. */
    protected function datosEdicion(CatalogoActividad $plantilla, array $cambios = []): array
    {
        return array_diff_key($this->datosPlantilla($cambios + ['version_base' => (string) $plantilla->versionActual()->value('numero')]),
            ['codigo' => true, 'activo' => true]);
    }

    protected function plantilla(string $codigo, array $version = [], bool $activo = true): CatalogoActividad
    {
        $plantilla = new CatalogoActividad;
        $plantilla->forceFill(['codigo' => $codigo, 'activo' => $activo])->save();
        $fila = new VersionCatalogoActividad;
        $fila->forceFill($version + ['catalogo_actividad_id' => $plantilla->id, 'numero' => 1, 'nombre' => 'Plantilla '.$codigo,
            'periodicidad' => 'bajo_demanda', 'evidencia_requerida' => false])->save();
        $fila->criterios()->forceCreate(['orden' => 1, 'descripcion' => 'Criterio de '.$codigo, 'obligatorio' => true]);

        return $plantilla;
    }

    protected function regla(CatalogoActividad $plantilla, NivelAplicacion $nivel, Proceso $proceso, ?int $destino = null, bool $activa = true): AplicacionCatalogo
    {
        $regla = new AplicacionCatalogo;
        $regla->forceFill(['catalogo_actividad_id' => $plantilla->id, 'nivel' => $nivel, 'proceso_id' => $proceso->id,
            'subarea_id' => $nivel === NivelAplicacion::Subarea ? $destino : null,
            'tipo_activo_id' => $nivel === NivelAplicacion::TipoActivo ? $destino : null,
            'activo_id' => $nivel === NivelAplicacion::Activo ? $destino : null,
            'clave_alcance' => AplicacionCatalogo::clave($nivel, $proceso->id, $destino), 'activo' => $activa])->save();

        return $regla;
    }
}
