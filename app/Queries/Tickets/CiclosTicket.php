<?php

namespace App\Queries\Tickets;

use App\Enums\DecisionVerificacionTicket;
use App\Enums\EstadoRectificacionTicket;
use App\Enums\EstadoTicket;
use App\Enums\OrigenReaperturaTicket;
use App\Enums\TipoSeguimientoTicket;
use App\Models\ReaperturaTicket;
use App\Models\SeguimientoTicket;
use App\Models\Ticket;
use App\Models\VerificacionTicket;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * B-27 (D-07 §4.4.4 y §4.4.8; D-11 §2.2): ciclos de resolución y primera verificación válida de un ticket, reconstruidos
 * solo con registros inmutables (verificaciones con su ciclo, rectificaciones, reaperturas_ticket y seguimientos). No
 * usa `cerrado_at`, que una reapertura anula, ni escribe nada.
 *
 * - Primera verificación válida: la primera verificación «conforme» (menor id) que no haya quedado rectificada por una
 *   solicitud autorizada. Una reapertura del solicitante (B-19) o por conformidad invalidada no la rectifica: el tiempo
 *   de resolución anterior se conserva. Las verificaciones rectificadas siguen disponibles para auditoría.
 * - Ciclo de resolución: tramo que empieza en el registro del ticket o en una reapertura y termina con la verificación
 *   conforme que lo cerró (válida o rectificada después); el último queda abierto si el ticket no está cerrado.
 *   Cada reapertura se asocia a la verificación que reabrió: B-19 y B-28 la registran en `reaperturas_ticket`; la
 *   reapertura por conformidad invalidada (ReabrirTicketInvalidado, sin registro de ciclo) se reconoce por su
 *   seguimiento de tipo «reapertura» no citado por ningún ciclo.
 */
class CiclosTicket
{
    public const ORIGEN_REGISTRO = 'registro';

    public const ORIGEN_INVALIDADA = 'conformidad_invalidada';

    /** Datos anteriores o anómalos: hubo otra verificación tras un cierre sin reapertura reconocible. */
    public const ORIGEN_SIN_REGISTRO = 'sin_registro';

    /** Relaciones que la reconstrucción necesita; el llamador puede precargarlas para evitar consultas por ticket. */
    public const RELACIONES = ['resoluciones', 'verificaciones.rectificaciones', 'reaperturas', 'seguimientos'];

    public function primeraVerificacionValida(Ticket $ticket): ?VerificacionTicket
    {
        $ticket->loadMissing(self::RELACIONES);

        return $ticket->verificaciones->sortBy('id')
            ->first(fn (VerificacionTicket $v) => $v->decision === DecisionVerificacionTicket::Conforme && ! $v->rectificada());
    }

    /**
     * @return list<array{numero: int, origen: string, etiqueta_origen: string, reapertura_id: ?int, inicio: ?CarbonInterface,
     *     fin: ?CarbonInterface, verificacion_id: ?int, ciclo_verificacion: ?int, rectificada: bool, valida: bool,
     *     sin_intervencion: bool, verificaciones: int, devoluciones: int, abierto: bool}>
     */
    public function ciclos(Ticket $ticket): array
    {
        $ticket->loadMissing(self::RELACIONES);
        $verificaciones = $ticket->verificaciones->sortBy('id')->values();
        $conformes = $verificaciones->filter(fn (VerificacionTicket $v) => $v->decision === DecisionVerificacionTicket::Conforme)->values();
        $reaperturas = $this->reaperturasPorVerificacion($ticket, $conformes);
        $resoluciones = $ticket->resoluciones->keyBy('id');

        $ciclos = [];
        $inicio = $ticket->created_at;
        $origen = ['clave' => self::ORIGEN_REGISTRO, 'reapertura_id' => null];
        $desdeId = 0;
        foreach ($conformes as $conforme) {
            $ciclos[] = $this->ciclo(count($ciclos) + 1, $origen, $inicio, $conforme, $verificaciones, $desdeId, $resoluciones);
            $desdeId = $conforme->id;
            $reapertura = $reaperturas[$conforme->id] ?? null;
            if ($reapertura === null) {
                // Cierre vigente; si aun así sigue otro tramo (datos anómalos), su inicio no se inventa.
                $inicio = null;
                $origen = ['clave' => self::ORIGEN_SIN_REGISTRO, 'reapertura_id' => null];

                continue;
            }
            $inicio = $reapertura['inicio'];
            $origen = $reapertura;
        }
        $abierto = $ticket->estado !== EstadoTicket::Cerrado;
        if ($conformes->isEmpty() || $abierto) {
            $ciclos[] = $this->ciclo(count($ciclos) + 1, $origen, $inicio, null, $verificaciones, $desdeId, $resoluciones);
        }

        return $ciclos;
    }

    /**
     * Primera verificación válida de cada ticket de la población, en una sola consulta (para informes futuros de M11).
     * No fija la marca temporal oficial de «resuelto» (pendiente de ratificar, D-11 §4): devuelve la verificación y el
     * llamador decide qué instante usar cuando se ratifique.
     *
     * @param  Builder<Ticket>  $tickets
     * @return Builder<VerificacionTicket>
     */
    public function primerasVerificacionesValidas(Builder $tickets): Builder
    {
        $validas = fn ($q) => $q->from('verificaciones_ticket as vv')
            ->where('vv.decision', DecisionVerificacionTicket::Conforme->value)
            ->whereNotExists(fn ($r) => $r->selectRaw('1')->from('rectificaciones_verificacion_ticket as rv')
                ->whereColumn('rv.verificacion_ticket_id', 'vv.id')
                ->where('rv.estado', EstadoRectificacionTicket::Autorizada->value));

        return VerificacionTicket::query()
            ->whereIn('verificaciones_ticket.ticket_id', (clone $tickets)->reorder()->select('tickets.id'))
            ->whereIn('verificaciones_ticket.id', fn ($q) => $validas($q)->selectRaw('min(vv.id)')->groupBy('vv.ticket_id'));
    }

    public static function etiquetaOrigen(string $origen): string
    {
        return match ($origen) {
            self::ORIGEN_REGISTRO => 'Registro del ticket',
            self::ORIGEN_INVALIDADA => 'Conformidad invalidada (reabierta por el verificador)',
            self::ORIGEN_SIN_REGISTRO => 'Reapertura sin registro de ciclo',
            default => OrigenReaperturaTicket::from($origen)->etiqueta(),
        };
    }

    /**
     * @param  Collection<int, VerificacionTicket>  $conformes
     * @return array<int, array{clave: string, reapertura_id: ?int, inicio: CarbonInterface}>
     */
    private function reaperturasPorVerificacion(Ticket $ticket, Collection $conformes): array
    {
        $porVerificacion = [];
        foreach ($ticket->reaperturas->sortBy('numero') as $reapertura) {
            /** @var ReaperturaTicket $reapertura */
            $porVerificacion[(int) $reapertura->verificacion_ticket_id] = ['clave' => $reapertura->origen->value,
                'reapertura_id' => $reapertura->id, 'inicio' => $reapertura->created_at];
        }
        $citados = $ticket->reaperturas->pluck('seguimiento_ticket_id')->map(fn ($id) => (int) $id)->all();
        $invalidadas = $ticket->seguimientos->sortBy('id')
            ->filter(fn (SeguimientoTicket $s) => $s->tipo === TipoSeguimientoTicket::Reapertura && ! in_array((int) $s->id, $citados, true));
        foreach ($invalidadas as $seguimiento) {
            // Se asocia al cierre conforme más antiguo todavía sin reapertura que sea anterior o simultáneo al seguimiento.
            $cierre = $conformes->first(fn (VerificacionTicket $v) => ! isset($porVerificacion[$v->id])
                && $v->created_at->lessThanOrEqualTo($seguimiento->created_at));
            if ($cierre !== null) {
                $porVerificacion[$cierre->id] = ['clave' => self::ORIGEN_INVALIDADA, 'reapertura_id' => null, 'inicio' => $seguimiento->created_at];
            }
        }

        return $porVerificacion;
    }

    /** @param  Collection<int, VerificacionTicket>  $verificaciones */
    private function ciclo(int $numero, array $origen, ?CarbonInterface $inicio, ?VerificacionTicket $cierre,
        Collection $verificaciones, int $desdeId, Collection $resoluciones): array
    {
        $tramo = $verificaciones->filter(fn (VerificacionTicket $v) => $v->id > $desdeId && ($cierre === null || $v->id <= $cierre->id));
        $rectificada = $cierre?->rectificada() ?? false;

        return [
            'numero' => $numero, 'origen' => $origen['clave'], 'etiqueta_origen' => self::etiquetaOrigen($origen['clave']),
            'reapertura_id' => $origen['reapertura_id'], 'inicio' => $inicio, 'fin' => $cierre?->created_at,
            'verificacion_id' => $cierre?->id, 'ciclo_verificacion' => $cierre?->ciclo, 'rectificada' => $rectificada,
            'valida' => $cierre !== null && ! $rectificada,
            'sin_intervencion' => (bool) ($cierre ? $resoluciones->get($cierre->resolucion_ticket_id)?->sin_intervencion : false),
            'verificaciones' => $tramo->count(),
            'devoluciones' => $tramo->filter(fn (VerificacionTicket $v) => $v->decision === DecisionVerificacionTicket::Devuelta)->count(),
            'abierto' => $cierre === null,
        ];
    }
}
