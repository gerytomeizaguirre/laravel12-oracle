<?php

namespace App\Support\Tickets;

use App\Enums\EstadoMantenimiento;
use App\Enums\EstadoSla;
use App\Enums\EstadoTicket;
use App\Enums\Rol;
use App\Enums\TipoMantenimiento;
use App\Models\Mantenimiento;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Ticket;
use App\Models\User;
use App\Notifications\AvisoInterno;
use App\Queries\Mantenimientos\SlaMantenimiento;
use App\Queries\Tickets\CiclosTicket;
use App\Queries\Tickets\SlaTicket;
use Illuminate\Database\Eloquent\Builder;

/**
 * Avisos internos (campana) de plazos de atención (SLA, D-34 provisional), al iniciar sesión: tickets abiertos cuya
 * respuesta o resolución está en riesgo o vencida, para su responsable y para los Supervisores del área con el proceso.
 * Una clave por ticket, meta, situación y destinatario evita duplicados. Sin tareas programadas ni canales externos.
 * También mantenimientos correctivos con plazo (docs/SLA_MANTENIMIENTOS.md), con el alcance de Mantenimiento::visiblePara.
 */
class AvisosSla
{
    public const MAX_TICKETS = 50;

    public function __construct(private SlaTicket $sla, private SlaMantenimiento $slaMantenimiento) {}

    public function sincronizar(User $usuario): int
    {
        if (! $usuario->puedeAcceder()) {
            return 0;
        }

        return ($usuario->tienePermiso('tickets.consultar') ? $this->tickets($usuario) : 0) + $this->mantenimientos($usuario);
    }

    /** Correctivos abiertos con plazo: del responsable y, para el Supervisor, los de sus áreas con proceso asignado. */
    private function mantenimientos(User $usuario): int
    {
        $politicas = SlaMantenimiento::politicas();
        if ($politicas->isEmpty() || ! $usuario->can('viewAny', Mantenimiento::class)) {
            return 0;
        }
        $consulta = Mantenimiento::query()->visiblePara($usuario)->where('tipo', TipoMantenimiento::Correctivo->value)->whereNotNull('prioridad_fijada_at')
            ->whereIn('estado', [EstadoMantenimiento::Programado->value, EstadoMantenimiento::EnEjecucion->value]);
        if ($usuario->rolDefinido() !== Rol::Supervisor) {
            $consulta->where('responsable_id', $usuario->id);
        }
        $enviados = 0;
        foreach ($consulta->orderBy('created_at')->limit(self::MAX_TICKETS)->get() as $m) {
            $evaluacion = $this->slaMantenimiento->evaluar($m, $politicas);
            foreach (['respuesta' => 'iniciar', 'resolucion' => 'finalizar'] as $fase => $texto) {
                $estado = $evaluacion[$fase]['estado'];
                if (! in_array($estado, [EstadoSla::EnRiesgo, EstadoSla::Incumplido], true) || $evaluacion[$fase]['real'] !== null) {
                    continue;
                }
                $vencido = $estado === EstadoSla::Incumplido;
                $clave = "sla-mnt:{$m->id}:{$fase}:{$estado->value}:{$usuario->id}";
                if ($usuario->notifications()->where('clave', $clave)->exists()) {
                    continue;
                }
                $usuario->notify(new AvisoInterno($vencido ? 'sla.mantenimiento_vencido' : 'sla.mantenimiento_riesgo', $clave,
                    ($vencido ? 'Plazo vencido' : 'Plazo por vencer').' en '.$m->codigo,
                    'Plazo para '.$texto.': '.$evaluacion[$fase]['vence']->timezone(Operacion::ZONA)->format('d/m/Y H:i').' · '.mb_substr($m->nombre, 0, 150),
                    'mantenimiento', (int) $m->id));
                $enviados++;
            }
        }

        return $enviados;
    }

    private function tickets(User $usuario): int
    {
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
