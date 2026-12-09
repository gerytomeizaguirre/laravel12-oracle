<?php

namespace App\Queries\Contabilidad;

use App\Enums\EjecucionMantenimiento;
use App\Models\Proveedor;
use App\Models\User;
use App\Support\Contabilidad\Importe;
use App\Support\Contabilidad\Jornada;
use Illuminate\Support\Collection;

/**
 * Plan v4: desglose legible de un conjunto de líneas de costo (ficha de mantenimiento, tarea o proyecto):
 * mano de obra por persona (horas × tarifa), contratación por empresa, materiales, otros costos y total.
 */
class DetalleCosto
{
    /**
     * @param  Collection<int, array<string, mixed>>  $lineas
     * @return array{filas: list<array{concepto: string, detalle: string, horas: ?float, centavos: int, nota: ?string}>,
     *     resumen: array<string, int|float>, ejecucion: ?EjecucionMantenimiento}
     */
    public static function de(Collection $lineas): array
    {
        $filas = [];
        $personas = User::query()->whereIn('id', $lineas->pluck('user_id')->filter()->unique())->pluck('name', 'id');
        foreach ($lineas->where('concepto', 'mano_obra')->groupBy('user_id') as $id => $grupo) {
            $tarifas = $grupo->pluck('tarifa')->filter()->unique()->values();
            $horas = round((float) $grupo->sum('horas'), 2);
            $nota = $tarifas->isEmpty() ? 'Sin tarifa por hora: el Administrador debe fijarla en Usuarios.'
                : ($grupo->contains('tarifa_actual', true) ? 'Incluye tiempo anterior a las tarifas, valorado con la tarifa actual.' : null);
            $horasExtra = round((float) $grupo->sum('horas_extra'), 2);
            if ($horasExtra > 0) {
                $nota = trim(($nota ?? '').' Incluye '.number_format($horasExtra, 2).' h extra aprobadas con recargo de '.Jornada::factorExtra().'×.');
            }
            $filas[] = ['concepto' => 'Mano de obra interna', 'detalle' => ($personas[$id] ?? 'Persona #'.$id)
                .($tarifas->isNotEmpty() ? ' ('.$tarifas->map(fn ($t) => Importe::de($t).'/h')->implode(', ').')' : ''),
                'horas' => $horas, 'centavos' => (int) $grupo->sum('centavos'), 'nota' => $nota];
        }
        $empresas = Proveedor::query()->whereIn('id', $lineas->pluck('proveedor_id')->filter()->unique())->get(['id', 'razon_social', 'nombre_comercial'])->keyBy('id');
        foreach ($lineas->where('concepto', 'contratacion')->groupBy('proveedor_id') as $id => $grupo) {
            $filas[] = ['concepto' => 'Contratación externa', 'detalle' => ($empresas[$id]?->nombre ?? 'Empresa #'.$id).($grupo->count() > 1 ? ' · '.$grupo->count().' tareas' : ''),
                'horas' => null, 'centavos' => (int) $grupo->sum('centavos'), 'nota' => null];
        }
        $materiales = $lineas->where('concepto', 'materiales');
        if ($materiales->isNotEmpty()) {
            $filas[] = ['concepto' => 'Materiales', 'detalle' => $materiales->pluck('referencia')->filter()->unique()->count().' material(es)',
                'horas' => null, 'centavos' => (int) $materiales->sum('centavos'), 'nota' => null];
        }
        $otros = $lineas->where('concepto', 'otros');
        if ($otros->isNotEmpty()) {
            $filas[] = ['concepto' => 'Otros costos', 'detalle' => $otros->count().' registro(s)', 'horas' => null, 'centavos' => (int) $otros->sum('centavos'), 'nota' => null];
        }
        $ejecutores = $lineas->whereIn('concepto', ['mano_obra', 'contratacion'])->map(fn ($l) => $l['concepto'] === 'contratacion' ? 'contratista' : 'propio');

        return ['filas' => $filas, 'resumen' => CostosOperacion::resumen($lineas), 'ejecucion' => EjecucionMantenimiento::desdeEjecutores($ejecutores)];
    }
}
