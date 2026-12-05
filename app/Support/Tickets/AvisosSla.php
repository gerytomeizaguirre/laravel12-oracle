<?php

namespace App\Support\Tickets;

use App\Enums\EstadoSla;
use App\Enums\EstadoTicket;
use App\Enums\Rol;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Ticket;
use App\Models\User;
use App\Notifications\AvisoInterno;
use App\Queries\Tickets\CiclosTicket;
use App\Queries\Tickets\SlaTicket;
use Illuminate\Database\Eloquent\Builder;

/**
 * Avisos internos (campana) de plazos de atención (SLA, D-34 provisional), al iniciar sesión: tickets abiertos cuya
 * respuesta o resolución está en riesgo o vencida, para su responsable y para los Supervisores del área con el proceso.
 * Una clave por ticket, meta, situación y destinatario evita duplicados. Sin tareas programadas ni canales externos.
 */
class AvisosSla
{
    public const MAX_TICKETS = 50;

    public function __construct(private SlaTicket $sla) {}

    public function sincronizar(User $usuario): int
    {
        if (! $usuario->puedeAcceder() || ! $usuario->tienePermiso('tickets.consultar')) {
            return 0;
        }
        $politicas = SlaTicket::politicas();
        if ($politicas->isEmpty()) {
            return 0;
        }
        $esSupervisor = $usuario->rolDefinido() === Rol::Supervisor;
        $tickets = Ticket::query()->where('estado', '!=', EstadoTicket::Cerrado->value)->whereNotNull('clasificado_at')
            ->where(fn (Builder $q) => $q->where('responsable_id', $usuario->id)
                ->when($esSupervisor, fn (Builder $s) => $s->orWhereIn('proceso_id', Proceso::query()->whereIn('id', $usuario->consultaProcesosAsignados())
                    ->whereIn('area_id', $usuario->idsAreasSupervisadas() ?: [0])->select('id'))))
            ->with(CiclosTicket::RELACIONES)->orderBy('created_at')->limit(self::MAX_TICKETS)->get();
        $enviados = 0;
        foreach ($tickets as $ticket) {
            $evaluacion = $this->sla->evaluar($ticket, $politicas);
            foreach (['respuesta' => 'la primera atención', 'resolucion' => 'la resolución'] as $fase => $texto) {
                $estado = $evaluacion[$fase]['estado'];
                if (! in_array($estado, [EstadoSla::EnRiesgo, EstadoSla::Incumplido], true) || $evaluacion[$fase]['real'] !== null) {
                    continue;
                }
                $vencido = $estado === EstadoSla::Incumplido;
                $clave = "sla:{$ticket->id}:{$fase}:{$estado->value}:{$usuario->id}";
                if ($usuario->notifications()->where('clave', $clave)->exists()) {
                    continue;
                }
                $usuario->notify(new AvisoInterno($vencido ? 'sla.vencido' : 'sla.riesgo', $clave,
                    ($vencido ? 'Plazo vencido' : 'Plazo por vencer').' en '.$ticket->codigo,
                    'Plazo de '.$texto.': '.$evaluacion[$fase]['vence']->timezone(Operacion::ZONA)->format('d/m/Y H:i').' · '.mb_substr($ticket->titulo, 0, 150),
                    'ticket', (int) $ticket->id));
                $enviados++;
            }
        }

        return $enviados;
    }
}
