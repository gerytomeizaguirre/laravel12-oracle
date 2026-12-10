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
 * - Total pagado = sueldo del período + horas extra aprobadas con recargo.
 *
 * Dos grupos, porque el trabajo de cada uno se mide distinto:
 * - Personal operativo (operadores): su trabajo son las tareas. Tiempo no asignado = jornada − horas ordinarias
 *   aplicadas; utilización = horas ordinarias aplicadas ÷ jornada.
 * - Supervisión y administración (Supervisores y Administradores): su trabajo es planificar, revisar, aprobar y
 *   administrar, que no se registra como tareas. No se mide utilización; la parte del sueldo que no está en tareas es
 *   costo de estructura (indirecto), que el Resumen de costos reparte por infraestructura (CostoEstructura).
 */
class ResumenSueldos
{
    public const OPERATIVO = 'operativo';

    public const ESTRUCTURA = 'estructura';

    public const GRUPOS = [self::OPERATIVO => 'Personal operativo', self::ESTRUCTURA => 'Supervisión y administración'];

    /** Botones de período de la pantalla Sueldos: siempre el período en curso (hoy, esta semana, este mes o este año). */
    public const PERIODOS = ['dia' => 'Día', 'semana' => 'Semana', 'mes' => 'Mes', 'anio' => 'Año'];

    public function __construct(private CostosOperacion $costos) {}

    /** @return Collection<int, array<string, mixed>> */
    public function para(User $actor, FiltrosCosto $f): Collection
    {
        $lineas = $this->costos->lineas($actor, $f)->where('concepto', 'mano_obra');
        $dias = Jornada::diasLaborales($f->desde, $f->hasta);
        $horasJornada = $dias * Jornada::horasDiarias();
        $personas = ResolverFiltrosReporte::personasVisibles($actor);
        if ($actor->rolDefinido() === Rol::Administrador) {
            // El sueldo de los Administradores solo lo ve el Administrador.
            $personas = $personas->merge(User::query()->where('rol', Rol::Administrador->value)->where('activo', true)->get(['id', 'name', 'rol']));
        }
        $personas = $personas->when($f->personaId, fn ($c) => $c->where('id', $f->personaId));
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
            $sueldo = (int) round($horasJornada * $tarifa);
            $operativo = $u?->rolDefinido() === Rol::Operador;
            $noAsignadas = $operativo ? round(max(0, $horasJornada - $ordinarias), 2) : 0.0;
            // Parte del sueldo que no está en tareas: en el personal de estructura es su costo indirecto.
            $fueraDeTareas = (int) round(max(0, $horasJornada - $ordinarias) * $tarifa);

            return [
                'id' => (int) $id, 'nombre' => $u?->name ?? 'Persona #'.$id, 'rol' => $u?->rolDefinido()?->etiqueta() ?? '',
                'grupo' => $operativo ? self::OPERATIVO : self::ESTRUCTURA,
                'tarifa' => $u?->tarifa_hora, 'horas_jornada' => $horasJornada, 'sueldo_periodo' => $sueldo,
                'horas_aplicadas' => $horasAplicadas, 'costo_aplicado' => (int) $propias->sum('centavos'),
                'horas_extra' => $horasExtra, 'costo_extra' => (int) $propias->sum('centavos_extra'),
                'horas_no_asignadas' => $noAsignadas, 'costo_no_asignado' => $operativo ? (int) round($noAsignadas * $tarifa) : 0,
                'utilizacion' => $operativo && $horasJornada > 0 ? round($ordinarias * 100 / $horasJornada, 1) : null,
                'costo_estructura' => $operativo ? 0 : $fueraDeTareas,
                'total_pagado' => $sueldo + (int) $propias->sum('centavos_extra'),
                'extra_pendiente' => round((float) ($pendientes[$id] ?? collect())->sum('horas_extra'), 2),
                'sin_tarifa' => $u?->tarifa_hora === null,
            ];
        })->filter(fn ($p) => ! $p['sin_tarifa'] || $p['horas_aplicadas'] > 0)
            ->sortBy(fn ($p) => [$p['grupo'] === self::OPERATIVO ? 0 : 1, $p['nombre']])->values();
    }

    /**
     * Totales de un conjunto de filas. La utilización se calcula solo con el personal operativo.
     *
     * @param  Collection<int, array<string, mixed>>  $filas
     * @return array<string, int|float|null>
     */
    public static function totales(Collection $filas): array
    {
        $t = [];
        foreach (['sueldo_periodo', 'horas_aplicadas', 'costo_aplicado', 'horas_extra', 'costo_extra', 'horas_no_asignadas', 'costo_no_asignado',
            'costo_estructura', 'total_pagado'] as $k) {
            $t[$k] = $filas->sum($k);
        }
        $operativos = $filas->where('grupo', self::OPERATIVO);
        $jornada = $operativos->sum('horas_jornada');
        $ordinarias = $operativos->sum('horas_aplicadas') - $operativos->sum('horas_extra');
        $t['utilizacion'] = $jornada > 0 ? round($ordinarias * 100 / $jornada, 1) : null;

        return $t;
    }

    /** @param Collection<int, array<string, mixed>> $filas @return array<string, array<string, int|float|null>> */
    public static function totalesPorGrupo(Collection $filas): array
    {
        $r = [];
        foreach (array_keys(self::GRUPOS) as $g) {
            $r[$g] = self::totales($filas->where('grupo', $g));
        }

        return $r;
    }
}
