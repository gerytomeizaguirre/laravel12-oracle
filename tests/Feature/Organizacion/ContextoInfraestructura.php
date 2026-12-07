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
    /** Infraestructura con uno o varios Supervisores (por defecto, uno nuevo). */
    protected function crearInfraestructura(?User $supervisor = null, array $datos = [], User ...$otros): InfraestructuraCritica
    {
        $supervisor ??= $this->crearSupervisor();
        $infraestructura = new InfraestructuraCritica;
        $infraestructura->forceFill($datos + ['codigo' => 'INF-'.fake()->unique()->numerify('#####'), 'nombre' => 'Infraestructura de prueba',
            'criticidad' => 'alta', 'estado' => 'operativa'])->save();
        $infraestructura->supervisores()->attach(collect([$supervisor, ...$otros])->pluck('id')->all());

        return $infraestructura;
    }

    protected function crearSupervisor(array $datos = []): User
    {
        return User::factory()->rol(Rol::Supervisor->value)->create($datos);
    }

    /** Operador asignado a una infraestructura (y, opcionalmente, a otras más). */
    protected function crearOperador(InfraestructuraCritica $infraestructura, array $datos = [], InfraestructuraCritica ...$otras): User
    {
        $operador = User::factory()->rol(Rol::Operador->value)->create($datos);
        $operador->infraestructuras()->attach(collect([$infraestructura, ...$otras])->pluck('id')->all());

        return $operador;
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
