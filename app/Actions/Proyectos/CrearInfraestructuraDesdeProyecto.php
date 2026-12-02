<?php

namespace App\Actions\Proyectos;

use App\Enums\Criticidad;
use App\Enums\EstadoInfraestructura;
use App\Enums\EstadoOperacion;
use App\Models\EventoMantenimiento;
use App\Models\InfraestructuraCritica;
use App\Models\ObraProyecto;
use App\Models\Proyecto;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Proyecto de construcción: al finalizar, una acción controlada crea la infraestructura construida en el área del
 * proyecto. Solo una vez por proyecto (columna única); los proyectos históricos no se convierten automáticamente.
 */
class CrearInfraestructuraDesdeProyecto
{
    public function guardarUbicacion(User $actor, Proyecto $proyecto, ?string $ubicacion): void
    {
        Gate::forUser($actor)->authorize('gestionarObra', $proyecto);
        DB::transaction(function () use ($actor, $proyecto, $ubicacion) {
            ObraProyecto::paraEscritura($proyecto)->forceFill(['ubicacion_prevista' => $ubicacion])->save();
            EventoMantenimiento::registrar($actor, 'proyecto.ubicacion', $ubicacion, ['proyecto_id' => $proyecto->id]);
        });
    }

    public function ejecutar(User $actor, Proyecto $proyecto, array $datos): InfraestructuraCritica
    {
        Gate::forUser($actor)->authorize('gestionarObra', $proyecto);

        return DB::transaction(function () use ($actor, $proyecto, $datos) {
            $actual = Proyecto::query()->with('operacion')->findOrFail($proyecto->id);
            $obra = ObraProyecto::paraEscritura($actual);
            if ($obra->infraestructura_creada_id !== null) {
                throw ValidationException::withMessages(['codigo' => 'Este proyecto ya generó su infraestructura.']);
            }
            if ($actual->operacion?->estado !== EstadoOperacion::Finalizada) {
                throw ValidationException::withMessages(['codigo' => 'La infraestructura se registra cuando el proyecto está finalizado.']);
            }
            if ($actual->operacion->area_id === null) {
                throw ValidationException::withMessages(['codigo' => 'El proyecto no tiene un área responsable.']);
            }
            if (InfraestructuraCritica::query()->where('codigo', $datos['codigo'])->exists()) {
                throw ValidationException::withMessages(['codigo' => 'Ya existe una infraestructura con ese código.']);
            }
            $infra = new InfraestructuraCritica;
            $infra->forceFill(['codigo' => $datos['codigo'], 'nombre' => $datos['nombre'], 'area_id' => $actual->operacion->area_id,
                'subarea_id' => $actual->operacion->subarea_id, 'ubicacion' => $obra->ubicacion_prevista,
                'descripcion' => 'Construida por el proyecto '.$actual->codigo.'.', 'criticidad' => Criticidad::from($datos['criticidad']),
                'estado' => EstadoInfraestructura::Operativa, 'creado_por_id' => $actor->id])->save();
            $obra->forceFill(['infraestructura_creada_id' => $infra->id])->save();
            EventoMantenimiento::registrar($actor, 'proyecto.infraestructura_creada', $infra->codigo.' · '.$infra->nombre, ['proyecto_id' => $actual->id]);

            return $infra;
        });
    }
}
