<?php

namespace App\Queries\Tickets;

use App\Enums\DecisionVerificacionTicket;
use App\Enums\EstadoRectificacionTicket;
use App\Enums\EstadoTicket;
use App\Enums\TipoSeguimientoTicket;
use App\Models\Ticket;
use Carbon\CarbonInterface;

/**
 * M7.4 (RF-061) y B-27 (D-07 §4.4.4, §4.4.7 y §4.4.8): tiempos de un ticket calculados solo con marcas reales del
 * servidor; sin SLA, metas ni plazos.
 * - Primera atención: primer paso de «asignado» a «en atención»; una reasignación o reapertura no la reemplaza.
 * - Resolución verificada: se mide sobre la primera verificación válida (CiclosTicket), la primera conforme no
 *   rectificada. Una reapertura no borra ese tiempo; una rectificación autorizada lo desplaza a la siguiente
 *   verificación conforme. Se conserva la marca existente (instante de la propuesta verificada) y se informa aparte el
 *   instante de la verificación: la marca oficial sigue pendiente de ratificar (D-11 §4).
 * - Cierre verificado vigente: `cerrado_at`; una reapertura lo anula y el tiempo se mide hasta el nuevo cierre.
 * - Cierre sin intervención: si la primera verificación válida recae en una propuesta sin intervención (B-20), el
 *   ticket queda fuera del indicador de primera atención y se muestra aparte (D-07 §4.4.7).
 * Precarga recomendada: `seguimientos` y CiclosTicket::RELACIONES (se completan con loadMissing si faltan).
 */
class IndicadoresTicket
{
    public function __construct(private CiclosTicket $ciclos) {}

    /**
     * @return array{abierto: bool, atencion: ?int, resolucion: ?int, verificacion_valida: ?int, cierre: ?int,
     *     primera_propuesta: ?int, devoluciones: int, reaperturas: int, rectificaciones: int, ciclos: int,
     *     cierre_sin_intervencion: bool}
     */
    public function calcular(Ticket $ticket): array
    {
        $ticket->loadMissing(CiclosTicket::RELACIONES);
        $inicio = $ticket->created_at;
        $atencion = $ticket->seguimientos->filter(fn ($s) => $s->estado_nuevo === EstadoTicket::EnAtencion
            && $s->estado_anterior === EstadoTicket::Asignado)->min('created_at');
        $cerrado = $ticket->estado === EstadoTicket::Cerrado && $ticket->cerrado_at !== null;
        $valida = $this->ciclos->primeraVerificacionValida($ticket);
        $resolucion = $valida ? $ticket->resoluciones->firstWhere('id', $valida->resolucion_ticket_id) : null;

        return [
            'abierto' => ! $cerrado,
            'atencion' => self::minutos($inicio, $atencion),
            'resolucion' => self::minutos($inicio, $resolucion?->created_at),
            'verificacion_valida' => self::minutos($inicio, $valida?->created_at),
            'cierre' => $cerrado ? self::minutos($inicio, $ticket->cerrado_at) : null,
            'primera_propuesta' => self::minutos($inicio, $ticket->resoluciones->sortBy('numero')->first()?->created_at),
            // Cada decisión «devuelta» de cualquier ciclo de verificación cuenta una vez.
            'devoluciones' => $ticket->verificaciones->filter(fn ($v) => $v->decision === DecisionVerificacionTicket::Devuelta)->count(),
            // Reaperturas del solicitante (B-19) y por conformidad invalidada; las rectificaciones se cuentan aparte.
            'reaperturas' => $ticket->seguimientos->where('tipo', TipoSeguimientoTicket::Reapertura)->count(),
            'rectificaciones' => $ticket->verificaciones->sum(fn ($v) => $v->rectificaciones
                ->filter(fn ($r) => $r->estado === EstadoRectificacionTicket::Autorizada)->count()),
            'ciclos' => count($this->ciclos->ciclos($ticket)),
            'cierre_sin_intervencion' => (bool) $resolucion?->sin_intervencion,
        ];
    }

    private static function minutos(?CarbonInterface $desde, mixed $hasta): ?int
    {
        return $desde === null || $hasta === null ? null : max(0, (int) $desde->diffInMinutes($hasta));
    }
}
