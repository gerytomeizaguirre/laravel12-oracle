<?php

namespace App\Queries\Tickets;

use App\Enums\DecisionVerificacionTicket;
use App\Enums\EstadoTicket;
use App\Enums\TipoSeguimientoTicket;
use App\Models\Ticket;
use Carbon\CarbonInterface;

/**
 * M7.4 (RF-061): tiempos de un ticket calculados solo con marcas reales del servidor; sin SLA, metas ni plazos.
 * - Primera atención: primer paso a «En atención». Si el ticket se reasigna y vuelve a atención, cuenta la primera.
 * - Resolución verificada: propuesta que obtuvo la conformidad vigente; las devoluciones prolongan el tiempo.
 * - Cierre verificado: `cerrado_at`; una reapertura lo anula y el tiempo se mide hasta el nuevo cierre.
 * Requiere el ticket con `seguimientos` y `resoluciones.verificacion` cargados.
 */
class IndicadoresTicket
{
    /** @return array{abierto: bool, atencion: ?int, resolucion: ?int, cierre: ?int, primera_propuesta: ?int, devoluciones: int, reaperturas: int} */
    public function calcular(Ticket $ticket): array
    {
        $inicio = $ticket->created_at;
        $atencion = $ticket->seguimientos->filter(fn ($s) => $s->estado_nuevo === EstadoTicket::EnAtencion
            && $s->estado_anterior === EstadoTicket::Asignado)->min('created_at');
        $resoluciones = $ticket->resoluciones->sortBy('numero');
        $cerrado = $ticket->estado === EstadoTicket::Cerrado && $ticket->cerrado_at !== null;
        $verificada = $cerrado ? $resoluciones->last() : null;

        return [
            'abierto' => ! $cerrado,
            'atencion' => self::minutos($inicio, $atencion),
            'resolucion' => $verificada?->verificacion?->decision === DecisionVerificacionTicket::Conforme ? self::minutos($inicio, $verificada->created_at) : null,
            'cierre' => $cerrado ? self::minutos($inicio, $ticket->cerrado_at) : null,
            'primera_propuesta' => self::minutos($inicio, $resoluciones->first()?->created_at),
            'devoluciones' => $resoluciones->filter(fn ($r) => $r->verificacion?->decision === DecisionVerificacionTicket::Devuelta)->count(),
            'reaperturas' => $ticket->seguimientos->where('tipo', TipoSeguimientoTicket::Reapertura)->count(),
        ];
    }

    private static function minutos(?CarbonInterface $desde, mixed $hasta): ?int
    {
        return $desde === null || $hasta === null ? null : max(0, (int) $desde->diffInMinutes($hasta));
    }
}
