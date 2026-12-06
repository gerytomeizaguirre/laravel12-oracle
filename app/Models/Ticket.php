<?php

namespace App\Models;

use App\Enums\EstadoTicket;
use App\Enums\Prioridad;
use App\Enums\Rol;
use App\Enums\TipoTicket;
use App\Support\Organizacion\AlcanceInfraestructura;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ticket (versión reducida): falla o solicitud sobre un activo. El Supervisor de su infraestructura lo evalúa y genera
 * el correctivo o lo descarta con motivo; el cierre del correctivo lo resuelve. El reporte original es permanente.
 */
class Ticket extends Model
{
    protected $fillable = [];

    protected static function booted(): void
    {
        static::updating(function (Ticket $ticket): void {
            if ($ticket->isDirty(['codigo', 'creado_por_id', 'created_at', 'proceso_id', 'subarea_id', 'activo_id', 'infraestructura_id', 'descripcion', 'titulo', 'ticket_anterior_id'])) {
                throw new \LogicException('El reporte original y el código del ticket son permanentes.');
            }
        });
        static::deleting(fn () => throw new \LogicException('Los tickets se conservan para su historial.'));
    }

    protected function casts(): array
    {
        return ['tipo' => TipoTicket::class, 'estado' => EstadoTicket::class, 'prioridad' => Prioridad::class,
            'clasificado_at' => 'datetime', 'cerrado_at' => 'datetime', 'evaluado_at' => 'datetime',
            'descartado_at' => 'datetime', 'resuelto_at' => 'datetime'];
    }

    public function proceso(): BelongsTo
    {
        return $this->belongsTo(Proceso::class);
    }

    public function activo(): BelongsTo
    {
        return $this->belongsTo(Activo::class);
    }

    public function infraestructura(): BelongsTo
    {
        return $this->belongsTo(InfraestructuraCritica::class, 'infraestructura_id');
    }

    public function creadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por_id');
    }

    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_id');
    }

    public function evaluadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'evaluado_por_id');
    }

    /** Correctivo generado desde el ticket. */
    public function mantenimiento(): BelongsTo
    {
        return $this->belongsTo(Mantenimiento::class)->withTrashed();
    }

    /**
     * Administrador, Auditor y Supervisor financiero: todos. Supervisor: los de sus infraestructuras y los propios.
     * Operador: los propios y los de los correctivos en los que tiene tareas.
     */
    public function scopeVisiblePara(Builder $query, User $actor): void
    {
        if (! $actor->puedeAcceder() || ! $actor->tienePermiso('tickets.consultar')) {
            $query->whereRaw('1 = 0');

            return;
        }
        $visibles = app(AlcanceInfraestructura::class)->visibles($actor);
        match ($actor->rolDefinido()) {
            Rol::Administrador, Rol::Auditor => null,
            Rol::Supervisor => $visibles === null ? null : $query->where(fn (Builder $q) => $q->where('creado_por_id', $actor->id)
                ->orWhereIn('infraestructura_id', $visibles ?: [0])
                ->orWhereHas('activo', fn (Builder $a) => $a->whereIn('infraestructura_id', $visibles ?: [0]))
                // Transición: también por proceso visible, hasta eliminar áreas y procesos.
                ->orWhereHas('proceso', fn (Builder $p) => $p->visiblePara($actor))),
            Rol::Operador => $query->where(fn (Builder $q) => $q->where('creado_por_id', $actor->id)
                ->orWhereHas('mantenimiento', fn (Builder $m) => $m->where('responsable_id', $actor->id)
                    ->orWhereHas('tareas', fn (Builder $t) => $t->asignadaA($actor->id)))),
            default => $query->whereRaw('1 = 0'),
        };
    }
}
