<?php

namespace Tests\Feature\Activos;

use App\Models\Activo;
use App\Models\Proceso;
use App\Models\Subarea;
use App\Models\TipoActivo;
use App\Models\User;

/** Datos mínimos de M3 creados directamente (sin auditoría) para preparar escenarios. */
trait ContextoActivos
{
    protected function proceso(array $datos = []): Proceso
    {
        $proceso = new Proceso;
        $proceso->forceFill($datos + ['codigo' => 'PR-'.fake()->unique()->numerify('#####'), 'nombre' => 'Proceso de prueba', 'activo' => true])->save();

        return $proceso;
    }

    protected function subarea(Proceso $proceso, array $datos = []): Subarea
    {
        $subarea = new Subarea;
        $subarea->forceFill($datos + ['proceso_id' => $proceso->id, 'codigo' => 'SUB-'.fake()->unique()->numerify('###'), 'nombre' => 'Subárea de prueba', 'activo' => true])->save();

        return $subarea;
    }

    /** Tipo activo, habilitado en los procesos indicados. */
    protected function tipo(array $procesos = [], array $datos = []): TipoActivo
    {
        $tipo = new TipoActivo;
        $tipo->forceFill($datos + ['codigo' => 'TIPO-'.fake()->unique()->numerify('###'), 'nombre' => 'Tipo de prueba', 'activo' => true])->save();
        foreach ($procesos as $proceso) {
            $tipo->procesos()->attach($proceso->id, ['activo' => true]);
        }

        return $tipo;
    }

    protected function activo(Proceso $proceso, TipoActivo $tipo, array $datos = []): Activo
    {
        $activo = new Activo;
        $activo->forceFill($datos + ['codigo' => 'ACT-'.fake()->unique()->numerify('#####'), 'nombre' => 'Equipo de prueba',
            'proceso_id' => $proceso->id, 'tipo_activo_id' => $tipo->id, 'estado_tecnico' => 'operativo', 'activo' => true])->save();

        return $activo;
    }

    protected function datosActivo(Proceso $proceso, TipoActivo $tipo, array $cambios = []): array
    {
        return $cambios + ['codigo' => 'GEN-001', 'nombre' => 'Generador principal', 'proceso_id' => $proceso->id,
            'tipo_activo_id' => $tipo->id, 'estado_tecnico' => 'operativo', 'activo' => '1',
            'descripcion' => 'Texto libre privado', 'especificaciones' => '500 kVA, 480 V'];
    }

    protected function lectorCon(string $rol, Proceso ...$procesos): User
    {
        $usuario = User::factory()->rol($rol)->create();
        foreach ($procesos as $proceso) {
            $proceso->usuarios()->attach($usuario, ['activo' => true]);
        }

        return $usuario;
    }
}
