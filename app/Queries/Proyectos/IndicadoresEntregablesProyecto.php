<?php

namespace App\Queries\Proyectos;

use App\Enums\EstadoPlanificacion;
use App\Enums\EstadoRecepcionEntregable;
use App\Models\EntregableProyecto;
use App\Models\Operacion;
use App\Models\Proyecto;
use Illuminate\Support\Collection;

/** Cumplimiento uniforme de entregables verificables; no representa obra ponderada ni avance financiero. */
class IndicadoresEntregablesProyecto
{
    public function __construct(private ConformidadEntregablesProyecto $conformidad) {}

    /** @param Collection<int, Proyecto> $proyectos
     * @return array<int, array{total:int, pendiente:int, presentado:int, devuelto:int, conforme:int, porcentaje:?float, vencidos:int}>
     */
    public function paraProyectos(Collection $proyectos): array
    {
        if ($proyectos->isEmpty()) {
            return [];
        }
        $entregables = EntregableProyecto::query()->whereIn('proyecto_id', $proyectos->pluck('id'))
            ->where('estado', EstadoPlanificacion::Planificado->value)
            ->whereHas('hito', fn ($q) => $q->where('estado', EstadoPlanificacion::Planificado->value))
            ->with(['presentaciones' => fn ($q) => $q->orderByDesc('numero')->with('decision')])->get();
        $hoy = Operacion::hoy();
        $resultado = [];
        foreach ($proyectos as $proyecto) {
            $grupo = $entregables->where('proyecto_id', $proyecto->id);
            $conteos = ['total' => $grupo->count(), 'pendiente' => 0, 'presentado' => 0,
                'devuelto' => 0, 'conforme' => 0, 'porcentaje' => null, 'vencidos' => 0];
            foreach ($grupo as $entregable) {
                $estado = $this->conformidad->estado($entregable);
                $conteos[$estado->value]++;
                if ($estado !== EstadoRecepcionEntregable::Conforme && $entregable->fecha_comprometida !== null
                    && $entregable->fecha_comprometida->format('Y-m-d') < $hoy) {
                    $conteos['vencidos']++;
                }
            }
            $conteos['porcentaje'] = $conteos['total'] > 0 ? round($conteos['conforme'] * 100 / $conteos['total'], 1) : null;
            $resultado[$proyecto->id] = $conteos;
        }

        return $resultado;
    }
}
