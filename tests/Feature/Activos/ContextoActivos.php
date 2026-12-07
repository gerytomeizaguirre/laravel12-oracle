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

    /** Tipo global; el argumento de procesos se conserva solo para escenarios históricos en conversión. */
    protected function tipo(array $procesos = [], array $datos = []): TipoActivo
    {
        $tipo = new TipoActivo;
        $tipo->forceFill($datos + ['codigo' => 'TIPO-'.fake()->unique()->numerify('###'), 'nombre' => 'Tipo de prueba', 'activo' => true])->save();

        return $tipo;
    }

    protected function activo(Proceso $proceso, TipoActivo $tipo, array $datos = []): Activo
    {
        $activo = new Activo;
        unset($datos['proceso_id'], $datos['subarea_id']);
        $activo->forceFill($datos + ['codigo' => 'ACT-'.fake()->unique()->numerify('#####'), 'nombre' => 'Equipo de prueba',
            'tipo_activo_id' => $tipo->id, 'estado_tecnico' => 'operativo', 'activo' => true])
            ->forceFill(['infraestructura_id' => $datos['infraestructura_id'] ?? $this->infraestructuraPuente($proceso)->id])->save();
        $this->completarPuente(InfraestructuraCritica::query()->findOrFail($activo->infraestructura_id), $proceso->area_id);

        return $activo;
    }

    protected function datosActivo(Proceso $proceso, TipoActivo $tipo, array $cambios = []): array
    {
        return $cambios + ['codigo' => 'GEN-001', 'nombre' => 'Generador principal',
            'infraestructura_id' => $this->infraestructuraPuente($proceso)->id,
            'tipo_activo_id' => $tipo->id, 'estado_tecnico' => 'operativo', 'activo' => '1',
            'descripcion' => 'Texto libre privado', 'especificaciones' => '500 kVA, 480 V'];
    }

    /**
     * Puente temporal (subetapas 2.1 a 2.8): los escenarios anteriores todavía preparan áreas y procesos. El activo
     * queda en una infraestructura por área (o por proceso, si no tiene área), sin guardar área, proceso ni subárea.
     * Su titular es el primer Supervisor activo del área y en ella trabajan los operadores del área sin base. Se
     * retira con la migración final, al convertir estas pruebas a ContextoInfraestructura.
     */
    protected function infraestructuraPuente(Proceso $proceso): InfraestructuraCritica
    {
        $codigo = $proceso->area_id !== null ? 'PUENTE-A'.$proceso->area_id : 'PUENTE-P'.$proceso->id;
        $infraestructura = InfraestructuraCritica::query()->where('codigo', $codigo)->first();
        if ($infraestructura === null) {
            $infraestructura = new InfraestructuraCritica;
            $infraestructura->forceFill(['codigo' => $codigo, 'nombre' => 'Infraestructura de prueba '.$codigo,
                'criticidad' => 'alta', 'estado' => 'operativa'])->save();
        }

        return $this->completarPuente($infraestructura, $proceso->area_id);
    }

    /** Completa el titular (primer Supervisor activo del área) y la base de los operadores del área que no la tengan. */
    protected function completarPuente(InfraestructuraCritica $infraestructura, ?int $areaId): InfraestructuraCritica
    {
        if ($areaId === null) {
            return $infraestructura;
        }
        if ($infraestructura->supervisor_id === null) {
            $titular = User::query()->where('activo', true)->where('rol', 'supervisor')->where('supervisor_financiero', false)
                ->whereIn('id', DB::table('area_supervisor')->where('area_id', $areaId)->select('user_id'))->orderBy('id')->value('id');
            if ($titular !== null) {
                $infraestructura->forceFill(['supervisor_id' => $titular])->save();
            }
        }
        User::query()->where('rol', 'operador')->where('area_id', $areaId)->whereNull('infraestructura_base_id')
            ->update(['infraestructura_base_id' => $infraestructura->id]);

        return $infraestructura;
    }

    protected function lectorCon(string $rol, Proceso ...$procesos): User
    {
        $usuario = User::factory()->rol($rol)->create();
        foreach ($procesos as $proceso) {
            $proceso->usuarios()->attach($usuario, ['activo' => true]);
            $infraestructura = $this->infraestructuraPuente($proceso);
            if ($rol === 'supervisor') {
                $infraestructura->forceFill(['supervisor_id' => $usuario->id])->save();
            } elseif ($rol === 'operador' && $usuario->infraestructura_base_id === null) {
                $usuario->forceFill(['infraestructura_base_id' => $infraestructura->id])->save();
            }
        }

        return $usuario;
    }
}
