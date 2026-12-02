<?php

namespace App\Queries\Tickets;

use App\Enums\EstadoReportePublico;
use App\Enums\EstadoTicket;
use App\Models\ReportePublico;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Bandeja única de Operaciones → Tickets (Fase 1, D.1): tickets internos y reportes públicos por QR en una sola lista,
 * cada uno con su propio alcance (visiblePara) y su propio permiso. Los filtros de estado agrupan los estados existentes
 * de cada origen sin crear estados nuevos ni convertir un reporte en ticket.
 */
class BandejaTickets
{
    public const FILTROS = ['todos', 'internos', 'qr', 'pendientes', 'en_atencion', 'cerrados'];

    /** Correspondencia de los filtros con los estados existentes de cada origen. */
    public const GRUPOS = [
        'pendientes' => [
            'ticket' => [EstadoTicket::PendienteClasificacion, EstadoTicket::PendienteAsignacion, EstadoTicket::Asignado],
            'qr' => [EstadoReportePublico::Recibido, EstadoReportePublico::Aceptado],
        ],
        'en_atencion' => [
            'ticket' => [EstadoTicket::EnAtencion, EstadoTicket::PendienteVerificacion],
            'qr' => [EstadoReportePublico::EnAtencion],
        ],
        'cerrados' => [
            'ticket' => [EstadoTicket::Cerrado],
            'qr' => [EstadoReportePublico::Rechazado, EstadoReportePublico::Duplicado, EstadoReportePublico::Verificado],
        ],
    ];

    public static function etiqueta(string $filtro): string
    {
        return match ($filtro) {
            'internos' => 'Internos',
            'qr' => 'Reportados por QR',
            'pendientes' => 'Pendientes',
            'en_atencion' => 'En atención',
            'cerrados' => 'Cerrados',
            default => 'Todos',
        };
    }

    /** Grupo del filtro de estado al que pertenece un estado de cualquiera de los dos orígenes. */
    public static function grupoDe(EstadoTicket|EstadoReportePublico $estado): string
    {
        $origen = $estado instanceof EstadoTicket ? 'ticket' : 'qr';
        foreach (self::GRUPOS as $grupo => $estados) {
            if (in_array($estado, $estados[$origen], true)) {
                return $grupo;
            }
        }

        return 'pendientes';
    }

    /**
     * @return LengthAwarePaginator con elementos ['origen' => 'ticket'|'qr', 'modelo' => Ticket|ReportePublico]
     */
    public function paginar(User $actor, string $filtro, ?string $busqueda, bool $verTickets, bool $verQr, int $porPagina = 20): LengthAwarePaginator
    {
        $incluirTickets = $verTickets && $filtro !== 'qr';
        $incluirQr = $verQr && $filtro !== 'internos';
        $grupo = self::GRUPOS[$filtro] ?? null;
        $q = $busqueda !== null && $busqueda !== '' ? '%'.addcslashes($busqueda, '%_\\').'%' : null;

        $partes = [];
        if ($incluirTickets) {
            $partes[] = Ticket::query()->visiblePara($actor)
                ->when($grupo, fn ($c) => $c->whereIn('estado', array_map(fn ($e) => $e->value, $grupo['ticket'])))
                ->when($q, fn ($c) => $c->where(fn ($b) => $b->where('codigo', 'like', $q)->orWhere('titulo', 'like', $q)))
                ->toBase()->select([DB::raw("'ticket' as origen"), 'tickets.id', 'tickets.created_at']);
        }
        if ($incluirQr) {
            $partes[] = ReportePublico::query()->visiblePara($actor)
                ->when($grupo, fn ($c) => $c->whereIn('estado', array_map(fn ($e) => $e->value, $grupo['qr'])))
                ->when($q, fn ($c) => $c->where(fn ($b) => $b->where('codigo', 'like', $q)->orWhere('descripcion', 'like', $q)))
                ->toBase()->select([DB::raw("'qr' as origen"), 'reportes_publicos.id', 'reportes_publicos.created_at']);
        }
        if ($partes === []) {
            // Sin permiso para ningún origen solicitado: bandeja vacía, no consulta global.
            $partes[] = Ticket::query()->whereRaw('1 = 0')->toBase()->select([DB::raw("'ticket' as origen"), 'tickets.id', 'tickets.created_at']);
        }
        $consulta = array_shift($partes);
        foreach ($partes as $parte) {
            $consulta->unionAll($parte);
        }
        $pagina = $consulta->orderByDesc('created_at')->orderByDesc('id')->paginate($porPagina)->withQueryString();

        $filas = collect($pagina->items());
        $tickets = Ticket::query()->whereIn('id', $filas->where('origen', 'ticket')->pluck('id'))
            ->with(['proceso:id,codigo,nombre', 'activo:id,codigo,nombre', 'responsable:id,name', 'creadoPor:id,name'])->get()->keyBy('id');
        $reportes = ReportePublico::query()->whereIn('id', $filas->where('origen', 'qr')->pluck('id'))
            ->with(['activo:id,codigo,nombre,proceso_id', 'activo.proceso:id,codigo', 'mantenimiento:id,codigo'])->get()->keyBy('id');

        return $pagina->setCollection($filas->map(fn ($f) => [
            'origen' => $f->origen,
            'modelo' => $f->origen === 'ticket' ? $tickets->get($f->id) : $reportes->get($f->id),
        ])->filter(fn ($f) => $f['modelo'] !== null)->values());
    }
}
