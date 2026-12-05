<?php

namespace App\Queries\Activos;

use App\Models\Activo;
use App\Models\DocumentoActivo;
use App\Models\Mantenimiento;
use App\Models\Operacion;
use App\Models\PeriodoIndisponibilidad;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Reportes\CatalogoReportes;
use App\Support\Reportes\FiltrosReporte;
use Carbon\CarbonImmutable;

/**
 * Informe PDF de un activo (docs/ACTIVOS_DOCUMENTOS_INFORME.md): ficha técnica, cobertura preventiva, documentos
 * vigentes y los últimos 12 meses de mantenimientos, fallas, confiabilidad (MTTR y MTBF) y tickets. Cada sección usa el
 * alcance de quien lo genera (visiblePara y Policies) y no incluye importes.
 */
class InformeActivo
{
    /** @return array<string, mixed> */
    public function datos(User $actor, Activo $activo): array
    {
        $activo->loadMissing(['tipo:id,codigo,nombre', 'proceso:id,codigo,nombre,area_id', 'proceso.area:id,nombre', 'subarea:id,codigo,nombre',
            'responsable:id,name', 'infraestructura:id,codigo,nombre']);
        $hasta = CarbonImmutable::now(Operacion::ZONA);
        $desde = $hasta->subYear()->addDay();
        [$inicioUtc, $finUtc] = [$desde->startOfDay()->utc(), $hasta->addDay()->startOfDay()->utc()];

        $confiabilidad = collect(app(CatalogoReportes::class)->obtener('confiabilidad')?->filas($actor,
            new FiltrosReporte('periodo', $desde->toDateString(), $hasta->toDateString(), null, $activo->proceso), 0, 500) ?? [])
            ->firstWhere('codigo', $activo->codigo);

        return [
            'activo' => $activo,
            'desde' => $desde, 'hasta' => $hasta,
            'sinPlan' => CoberturaPreventiva::idsSinPlan([(int) $activo->id]) !== [],
            'documentos' => DocumentoActivo::query()->vigentes()->where('activo_id', $activo->id)->orderBy('tipo')->orderBy('titulo')->get(),
            'mantenimientos' => Mantenimiento::query()->where('activo_id', $activo->id)->visiblePara($actor)
                ->where(fn ($q) => $q->whereDate('fecha_programada', '>=', $desde->toDateString())->orWhereIn('estado', ['programado', 'en_ejecucion']))
                ->orderByDesc('fecha_programada')->limit(60)->get(['id', 'codigo', 'nombre', 'tipo', 'estado', 'fecha_programada', 'finalizado_at']),
            'fallas' => PeriodoIndisponibilidad::query()->where('activo_id', $activo->id)
                ->where('inicio_real_at', '<', $finUtc)->where(fn ($q) => $q->whereNull('fin_real_at')->orWhere('fin_real_at', '>=', $inicioUtc))
                ->orderByDesc('inicio_real_at')->limit(60)->get(['id', 'inicio_real_at', 'fin_real_at', 'programada', 'causa']),
            'confiabilidad' => $confiabilidad,
            'tickets' => $actor->can('viewAny', Ticket::class)
                ? Ticket::query()->where('activo_id', $activo->id)->visiblePara($actor)->where('created_at', '>=', $inicioUtc)
                    ->orderByDesc('created_at')->limit(30)->get(['id', 'codigo', 'titulo', 'prioridad', 'estado', 'created_at'])
                : collect(),
        ];
    }
}
