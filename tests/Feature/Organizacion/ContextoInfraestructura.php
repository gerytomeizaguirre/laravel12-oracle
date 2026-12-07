<?php

namespace Tests\Feature\Organizacion;

use App\Enums\Rol;
use App\Models\Activo;
use App\Models\InfraestructuraCritica;
use App\Models\TipoActivo;
use App\Models\User;

/**
 * Datos mínimos de la versión reducida, creados directamente (sin auditoría): infraestructura crítica con Supervisor
 * titular, operadores con infraestructura base, tipos de activo (catálogo común) y activos de una infraestructura.
 */
trait ContextoInfraestructura
{
    protected function crearInfraestructura(?User $supervisor = null, array $datos = []): InfraestructuraCritica
    {
        $supervisor ??= $this->crearSupervisor();
        $infraestructura = new InfraestructuraCritica;
        $infraestructura->forceFill($datos + ['codigo' => 'INF-'.fake()->unique()->numerify('#####'), 'nombre' => 'Infraestructura de prueba',
            'criticidad' => 'alta', 'estado' => 'operativa', 'supervisor_id' => $supervisor->id])->save();

        return $infraestructura;
    }

    protected function crearSupervisor(array $datos = []): User
    {
        return User::factory()->rol(Rol::Supervisor->value)->create($datos);
    }

    protected function crearOperador(InfraestructuraCritica $base, array $datos = []): User
    {
        return User::factory()->rol(Rol::Operador->value)->create($datos + ['infraestructura_base_id' => $base->id]);
    }

    protected function crearTipoActivo(array $datos = []): TipoActivo
    {
        $tipo = new TipoActivo;
        $tipo->forceFill($datos + ['codigo' => 'TIPO-'.fake()->unique()->numerify('####'), 'nombre' => 'Tipo de prueba', 'activo' => true])->save();

        return $tipo;
    }

    protected function crearActivo(InfraestructuraCritica $infraestructura, ?TipoActivo $tipo = null, array $datos = []): Activo
    {
        $activo = new Activo;
        $activo->forceFill($datos + ['codigo' => 'ACT-'.fake()->unique()->numerify('#####'), 'nombre' => 'Equipo de prueba',
            'infraestructura_id' => $infraestructura->id, 'tipo_activo_id' => ($tipo ?? $this->crearTipoActivo())->id,
            'estado_tecnico' => 'operativo', 'activo' => true])->save();

        return $activo;
    }
}
