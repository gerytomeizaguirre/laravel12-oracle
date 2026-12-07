<?php

namespace Tests\Feature\Activos;

use App\Models\Activo;
use App\Models\InfraestructuraCritica;
use App\Models\Proceso;
use App\Models\Subarea;
use App\Models\TipoActivo;
use App\Models\User;
use Illuminate\Support\Facades\DB;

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
            'proceso_id' => $proceso->id, 'tipo_activo_id' => $tipo->id, 'estado_tecnico' => 'operativo', 'activo' => true]
            + ['infraestructura_id' => $this->infraestructuraPuente($proceso)?->id])->save();
        if ($activo->infraestructura_id !== null) {
            $this->completarPuente(InfraestructuraCritica::query()->findOrFail($activo->infraestructura_id));
        }

        return $activo;
    }

    protected function datosActivo(Proceso $proceso, TipoActivo $tipo, array $cambios = []): array
    {
        return $cambios + ['codigo' => 'GEN-001', 'nombre' => 'Generador principal', 'proceso_id' => $proceso->id,
            'tipo_activo_id' => $tipo->id, 'estado_tecnico' => 'operativo', 'activo' => '1',
            'descripcion' => 'Texto libre privado', 'especificaciones' => '500 kVA, 480 V'];
    }

    /**
     * Puente temporal de la parte 2 (pasos C y D): el acceso ya no se concede por área ni por proceso, sino por
     * infraestructura. Mientras los escenarios anteriores sigan creando activos por proceso, el activo queda en la
     * infraestructura del área de su proceso, cuyo titular es el primer Supervisor activo del área y donde trabajan
     * los operadores de esa área sin infraestructura base. Se retira al convertir estas pruebas en el paso D.
     */
    protected function infraestructuraPuente(Proceso $proceso): ?InfraestructuraCritica
    {
        if ($proceso->area_id === null) {
            return null;
        }
        // Una sola infraestructura por área: la primera que exista o una nueva.
        $infraestructura = InfraestructuraCritica::query()->where('area_id', $proceso->area_id)->orderBy('id')->first();
        if ($infraestructura === null) {
            $infraestructura = new InfraestructuraCritica;
            $infraestructura->forceFill(['codigo' => 'PUENTE-'.$proceso->area_id, 'nombre' => 'Infraestructura del área '.$proceso->area_id,
                'area_id' => $proceso->area_id, 'criticidad' => 'alta', 'estado' => 'operativa'])->save();
        }

        return $this->completarPuente($infraestructura);
    }

    /** Completa el titular (primer Supervisor activo del área) y la base de los operadores del área que no la tengan. */
    protected function completarPuente(InfraestructuraCritica $infraestructura): InfraestructuraCritica
    {
        if ($infraestructura->area_id === null) {
            return $infraestructura;
        }
        if ($infraestructura->supervisor_id === null) {
            $titular = User::query()->where('activo', true)->where('rol', 'supervisor')->where('supervisor_financiero', false)
                ->whereIn('id', DB::table('area_supervisor')->where('area_id', $infraestructura->area_id)->select('user_id'))->orderBy('id')->value('id');
            if ($titular !== null) {
                $infraestructura->forceFill(['supervisor_id' => $titular])->save();
            }
        }
        User::query()->where('rol', 'operador')->where('area_id', $infraestructura->area_id)->whereNull('infraestructura_base_id')
            ->update(['infraestructura_base_id' => $infraestructura->id]);

        return $infraestructura;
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
