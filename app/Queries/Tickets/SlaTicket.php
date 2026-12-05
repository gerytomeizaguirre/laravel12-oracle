<?php

namespace App\Queries\Tickets;

use App\Enums\EstadoSla;
use App\Enums\EstadoTicket;
use App\Models\PoliticaSla;
use App\Models\Ticket;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Plazos de atención (SLA, D-34 provisional; docs/SLA_TICKETS.md). Solo cálculo, sin escrituras.
 *
 * - Política: la versión de la prioridad del ticket vigente cuando se clasificó (cuando se fijó la prioridad).
 * - Reloj: desde el registro del ticket, en horas naturales, como los tiempos oficiales de IndicadoresTicket.
 * - Respuesta: primer paso de «asignado» a «en atención» (misma marca que IndicadoresTicket).
 * - Resolución: propuesta de la primera verificación válida (CiclosTicket). Una propuesta aún sin verificar se evalúa
 *   «por verificar» con su propio instante: la espera del solicitante no penaliza. Una devolución reanuda el reloj.
 * - En riesgo: consumido el 75 % del plazo sin la marca. Cierre sin intervención: la respuesta no aplica.
 */
class SlaTicket
{
    public const UMBRAL_RIESGO = 0.75;

    public function __construct(private CiclosTicket $ciclos) {}

    /** @return Collection<int, PoliticaSla> todas las versiones, para evaluar varios tickets sin repetir consultas. */
    public static function politicas(): Collection
    {
        return PoliticaSla::query()->where('ambito', 'ticket')->orderBy('vigente_desde')->orderBy('id')->get();
    }

    public static function politicaPara(Ticket $ticket, Collection $politicas): ?PoliticaSla
    {
        if ($ticket->prioridad === null || $ticket->clasificado_at === null) {
            return null;
        }

        return $politicas->filter(fn (PoliticaSla $p) => $p->prioridad === $ticket->prioridad && $p->vigente_desde->lte($ticket->clasificado_at))->last();
    }

    /**
     * @return array{politica: ?PoliticaSla, estado: EstadoSla, respuesta: array{vence: ?CarbonInterface, real: ?CarbonInterface, estado: EstadoSla},
     *     resolucion: array{vence: ?CarbonInterface, real: ?CarbonInterface, estado: EstadoSla, por_verificar: bool}}
     */
    public function evaluar(Ticket $ticket, ?Collection $politicas = null): array
    {
        $politica = self::politicaPara($ticket, $politicas ?? self::politicas());
        if ($politica === null) {
            $vacio = ['vence' => null, 'real' => null, 'estado' => EstadoSla::SinPolitica];

            return ['politica' => null, 'estado' => EstadoSla::SinPolitica, 'respuesta' => $vacio, 'resolucion' => $vacio + ['por_verificar' => false]];
        }
        $ticket->loadMissing(CiclosTicket::RELACIONES);
        $inicio = $ticket->created_at;
        $venceRespuesta = $inicio->copy()->addHours($politica->horas_respuesta);
        $venceResolucion = $inicio->copy()->addHours($politica->horas_resolucion);

        $valida = $this->ciclos->primeraVerificacionValida($ticket);
        $resolucion = $valida ? $ticket->resoluciones->firstWhere('id', $valida->resolucion_ticket_id) : null;
        $porVerificar = false;
        if ($resolucion === null && $ticket->estado === EstadoTicket::PendienteVerificacion) {
            $resolucion = $ticket->resoluciones->sortBy('numero')->last();
            $porVerificar = $resolucion !== null;
        }
        $sinIntervencion = (bool) $resolucion?->sin_intervencion;
        $atencion = $ticket->seguimientos->filter(fn ($s) => $s->estado_nuevo === EstadoTicket::EnAtencion
            && $s->estado_anterior === EstadoTicket::Asignado)->min('created_at');
        $cerrado = $ticket->estado === EstadoTicket::Cerrado;

        $respuesta = ['vence' => $venceRespuesta, 'real' => $atencion,
            'estado' => $sinIntervencion && $atencion === null ? EstadoSla::NoAplica : self::fase($inicio, $venceRespuesta, $atencion, $cerrado || $resolucion !== null)];
        $resolucionFase = ['vence' => $venceResolucion, 'real' => $resolucion?->created_at,
            'estado' => self::fase($inicio, $venceResolucion, $resolucion?->created_at, $cerrado), 'por_verificar' => $porVerificar];
        $peor = collect([$respuesta['estado'], $resolucionFase['estado']])->sortByDesc(fn (EstadoSla $e) => $e->gravedad())->first();

        return ['politica' => $politica, 'estado' => $peor, 'respuesta' => $respuesta, 'resolucion' => $resolucionFase];
    }

    /**
     * $concluido: el trabajo ya no puede marcar esta meta (sin marca: no aplica en vez de vencer para siempre).
     * Compartido con SlaMantenimiento.
     */
    public static function fase(CarbonInterface $inicio, CarbonInterface $vence, mixed $real, bool $concluido): EstadoSla
    {
        if ($real !== null) {
            return $real->lte($vence) ? EstadoSla::Cumplido : EstadoSla::Incumplido;
        }
        if ($concluido) {
            return EstadoSla::NoAplica;
        }
        $ahora = now();
        if ($ahora->gt($vence)) {
            return EstadoSla::Incumplido;
        }
        $total = max(1, $inicio->diffInSeconds($vence, true));

        return $inicio->diffInSeconds($ahora, true) / $total >= self::UMBRAL_RIESGO ? EstadoSla::EnRiesgo : EstadoSla::EnPlazo;
    }
}
