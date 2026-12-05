<?php

namespace App\Queries\Mantenimientos;

use App\Enums\EstadoMantenimiento;
use App\Enums\EstadoSla;
use App\Enums\TipoMantenimiento;
use App\Models\Mantenimiento;
use App\Models\PoliticaSla;
use App\Queries\Tickets\SlaTicket;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Plazos de atención (SLA) de mantenimientos correctivos (docs/SLA_MANTENIMIENTOS.md). Solo cálculo, sin escrituras.
 *
 * - Aplica a correctivos con prioridad. Política: la versión del ámbito «mantenimiento» vigente cuando se fijó la prioridad.
 * - Reloj: desde el registro del mantenimiento, en horas naturales, como en los tickets.
 * - Respuesta: inicio de la ejecución (iniciado_at). Resolución: finalización (finalizado_at).
 * - Cancelado sin la marca: no aplica. En riesgo al 75 % del plazo (SlaTicket::UMBRAL_RIESGO).
 */
class SlaMantenimiento
{
    public const AMBITO = 'mantenimiento';

    /** @return Collection<int, PoliticaSla> */
    public static function politicas(): Collection
    {
        return PoliticaSla::query()->where('ambito', self::AMBITO)->orderBy('vigente_desde')->orderBy('id')->get();
    }

    public static function aplica(Mantenimiento $mantenimiento): bool
    {
        return $mantenimiento->tipo === TipoMantenimiento::Correctivo;
    }

    public static function politicaPara(Mantenimiento $mantenimiento, Collection $politicas): ?PoliticaSla
    {
        if (! self::aplica($mantenimiento) || $mantenimiento->prioridad === null || $mantenimiento->prioridad_fijada_at === null) {
            return null;
        }

        return $politicas->filter(fn (PoliticaSla $p) => $p->prioridad === $mantenimiento->prioridad
            && $p->vigente_desde->lte($mantenimiento->prioridad_fijada_at))->last();
    }

    /**
     * @return array{politica: ?PoliticaSla, estado: EstadoSla, respuesta: array{vence: ?CarbonInterface, real: ?CarbonInterface, estado: EstadoSla},
     *     resolucion: array{vence: ?CarbonInterface, real: ?CarbonInterface, estado: EstadoSla}}
     */
    public function evaluar(Mantenimiento $mantenimiento, ?Collection $politicas = null): array
    {
        $politica = self::politicaPara($mantenimiento, $politicas ?? self::politicas());
        if ($politica === null) {
            $vacio = ['vence' => null, 'real' => null, 'estado' => self::aplica($mantenimiento) ? EstadoSla::SinPolitica : EstadoSla::NoAplica];

            return ['politica' => null, 'estado' => $vacio['estado'], 'respuesta' => $vacio, 'resolucion' => $vacio];
        }
        $inicio = $mantenimiento->created_at;
        $venceRespuesta = $inicio->copy()->addHours($politica->horas_respuesta);
        $venceResolucion = $inicio->copy()->addHours($politica->horas_resolucion);
        $cancelado = $mantenimiento->estado === EstadoMantenimiento::Cancelado || $mantenimiento->trashed();

        $respuesta = ['vence' => $venceRespuesta, 'real' => $mantenimiento->iniciado_at,
            'estado' => SlaTicket::fase($inicio, $venceRespuesta, $mantenimiento->iniciado_at, $cancelado || $mantenimiento->finalizado_at !== null)];
        $resolucion = ['vence' => $venceResolucion, 'real' => $mantenimiento->finalizado_at,
            'estado' => SlaTicket::fase($inicio, $venceResolucion, $mantenimiento->finalizado_at, $cancelado)];
        $peor = collect([$respuesta['estado'], $resolucion['estado']])->sortByDesc(fn (EstadoSla $e) => $e->gravedad())->first();

        return ['politica' => $politica, 'estado' => $peor, 'respuesta' => $respuesta, 'resolucion' => $resolucion];
    }
}
