<?php

namespace App\Queries\Operaciones;

use App\Contracts\Proyectos\ControlConformidadEntregables;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoRecepcion;
use App\Models\Actividad;
use App\Models\Evidencia;
use App\Models\Operacion;
use App\Models\RecepcionOrden;
use App\Models\Tarea;

/** Misma huella usada por la recepción M5 y por la vigencia del ticket M7. */
class ConformidadOrden
{
    public function __construct(private ControlConformidadEntregables $entregablesProyecto) {}

    public function huellaEjecucion(Operacion $operacion): string
    {
        $ids = $operacion->actividades()->pluck('id');
        $datos = [
            'actividades' => $operacion->actividades()->orderBy('id')->get(['id', 'estado', 'responsable_id', 'version_catalogo_actividad_id'])
                ->map(fn (Actividad $a) => [(int) $a->id, $a->estado->value, (int) $a->responsable_id, $a->version_catalogo_actividad_id === null ? null : (int) $a->version_catalogo_actividad_id])->all(),
            'tareas' => Tarea::query()->whereIn('actividad_id', $ids)->orderBy('id')->get(['id', 'actividad_id', 'estado'])
                ->map(fn (Tarea $t) => [(int) $t->id, (int) $t->actividad_id, $t->estado->value])->all(),
            'evidencias' => Evidencia::query()->whereIn('actividad_id', $ids)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all(),
        ];
        $intervencion = $operacion->intervencion()->first(['id', 'revision']);
        if ($intervencion !== null) {
            $datos['intervencion'] = [(int) $intervencion->id, (int) $intervencion->revision];
        }
        $entregables = $this->entregablesProyecto->huella($operacion);
        if ($entregables !== null) {
            $datos['entregables_proyecto'] = $entregables;
        }

        return hash('sha256', json_encode($datos, JSON_THROW_ON_ERROR));
    }

    public function ultimaRecepcion(Operacion $operacion): ?RecepcionOrden
    {
        return $operacion->recepciones()->orderByDesc('numero')->first();
    }

    public function conformidadVigente(Operacion $operacion, ?RecepcionOrden $ultima = null): bool
    {
        $ultima ??= $this->ultimaRecepcion($operacion);

        return $ultima?->estado === EstadoRecepcion::Conforme
            && $operacion->estado === EstadoOperacion::EnRevision
            && $ultima->huella_decision === $this->huellaEjecucion($operacion);
    }
}
