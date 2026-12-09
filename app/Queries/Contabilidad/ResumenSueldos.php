<?php

namespace App\Queries\Contabilidad;

use App\Enums\Rol;
use App\Models\HoraExtra;
use App\Models\User;
use App\Support\Contabilidad\Importe;
use App\Support\Contabilidad\Jornada;
use App\Support\Reportes\ResolverFiltrosReporte;
use Illuminate\Support\Collection;

/**
 * Plan v4 (C-7/C-8): sueldo del período por persona frente al tiempo aplicado a mantenimientos y proyectos.
 *
 * - Sueldo del período = horas de la jornada × días laborales × tarifa por hora (la vigente de la persona).
 * - Tiempo aplicado = horas registradas × tarifa congelada (las horas extra aprobadas con su recargo, aparte).
 * - Tiempo no asignado = jornada del período − horas ordinarias aplicadas (horas y Q).
 * - Utilización = horas ordinarias aplicadas ÷ horas de la jornada del período.
 * - Total pagado = sueldo del período + horas extra aprobadas con recargo.
 */
class ResumenSueldos
{
    public function __construct(private CostosOperacion $costos) {}

    /** @return Collection<int, array<string, mixed>> */
    public function para(User $actor, FiltrosCosto $f): Collection
    {
        $lineas = $this->costos->lineas($actor, $f)->where('concepto', 'mano_obra');
        $dias = Jornada::diasLaborales($f->desde, $f->hasta);
        $horasJornada = $dias * Jornada::horasDiarias();
        $personas = ResolverFiltrosReporte::personasVisibles($actor)->where('rol', '!=', Rol::Administrador->value)
            ->when($f->personaId, fn ($c) => $c->where('id', $f->personaId));
        $ids = $personas->pluck('id')->merge($lineas->pluck('user_id'))->unique()->values();
        $usuarios = User::query()->whereIn('id', $ids)->get(['id', 'name', 'rol', 'tarifa_hora'])->keyBy('id');
        $pendientes = HoraExtra::query()->whereIn('user_id', $ids)->where('estado', HoraExtra::POR_AUTORIZAR)
            ->whereBetween('fecha', [$f->desde, $f->hasta])->get()->groupBy('user_id');

        return $ids->map(function ($id) use ($usuarios, $lineas, $horasJornada, $pendientes) {
            $u = $usuarios[$id] ?? null;
            $propias = $lineas->where('user_id', $id);
            $horasAplicadas = round((float) $propias->sum('horas'), 2);
            $horasExtra = round((float) $propias->sum('horas_extra'), 2);
            $ordinarias = max(0, $horasAplicadas - $horasExtra);
            $tarifa = $u?->tarifa_hora === null ? 0 : Importe::centavos($u->tarifa_hora);
            $noAsignadas = round(max(0, $horasJornada - $ordinarias), 2);

            return [
                'id' => (int) $id, 'nombre' => $u?->name ?? 'Persona #'.$id, 'rol' => $u?->rolDefinido()?->etiqueta() ?? '',
                'tarifa' => $u?->tarifa_hora, 'horas_jornada' => $horasJornada, 'sueldo_periodo' => (int) round($horasJornada * $tarifa),
                'horas_aplicadas' => $horasAplicadas, 'costo_aplicado' => (int) $propias->sum('centavos'),
                'horas_extra' => $horasExtra, 'costo_extra' => (int) $propias->sum('centavos_extra'),
                'horas_no_asignadas' => $noAsignadas, 'costo_no_asignado' => (int) round($noAsignadas * $tarifa),
                'utilizacion' => $horasJornada > 0 ? round($ordinarias * 100 / $horasJornada, 1) : null,
                'total_pagado' => (int) round($horasJornada * $tarifa) + (int) $propias->sum('centavos_extra'),
                'extra_pendiente' => round((float) ($pendientes[$id] ?? collect())->sum('horas_extra'), 2),
                'sin_tarifa' => $u?->tarifa_hora === null,
            ];
        })->filter(fn ($p) => ! $p['sin_tarifa'] || $p['horas_aplicadas'] > 0)->sortBy('nombre')->values();
    }

    /** @param Collection<int, array<string, mixed>> $filas @return array<string, int|float> */
    public static function totales(Collection $filas): array
    {
        $t = [];
        foreach (['sueldo_periodo', 'horas_aplicadas', 'costo_aplicado', 'horas_extra', 'costo_extra', 'horas_no_asignadas', 'costo_no_asignado', 'total_pagado', 'horas_jornada'] as $k) {
            $t[$k] = $filas->sum($k);
        }
        $ordinarias = $t['horas_aplicadas'] - $t['horas_extra'];
        $t['utilizacion'] = $t['horas_jornada'] > 0 ? round($ordinarias * 100 / $t['horas_jornada'], 1) : null;

        return $t;
    }
}
