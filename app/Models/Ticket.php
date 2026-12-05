<?php

namespace App\Models;

use App\Enums\EstadoTicket;
use App\Enums\Prioridad;
use App\Enums\Rol;
use App\Enums\TipoTicket;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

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
        return ['tipo' => TipoTicket::class, 'estado' => EstadoTicket::class,
            'prioridad' => Prioridad::class, 'clasificado_at' => 'datetime', 'cerrado_at' => 'datetime'];
    }

    public function proceso(): BelongsTo
    {
        return $this->belongsTo(Proceso::class);
    }

    public function subarea(): BelongsTo
    {
        return $this->belongsTo(Subarea::class);
    }

    public function activo(): BelongsTo
    {
        return $this->belongsTo(Activo::class);
    }

    public function creadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por_id');
    }

    /** Fase 2: infraestructura crítica desde la que se reportó la falla (opcional, también sin activo concreto). */
    public function infraestructura(): BelongsTo
    {
        return $this->belongsTo(InfraestructuraCritica::class, 'infraestructura_id');
    }

    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_id');
    }

    public function clasificadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'clasificado_por_id');
    }

    public function asignaciones(): HasMany
    {
        return $this->hasMany(AsignacionTicket::class);
    }

    public function seguimientos(): HasMany
    {
        return $this->hasMany(SeguimientoTicket::class);
    }

    public function evidencias(): HasMany
    {
        return $this->hasMany(EvidenciaTicket::class);
    }

    public function ordenCorrectiva(): HasOne
    {
        return $this->hasOne(OrdenCorrectiva::class);
    }

    public function vinculosProyecto(): HasMany
    {
        return $this->hasMany(VinculoTicketProyecto::class);
    }

    public function proyectoVigente(): HasOne
    {
        return $this->hasOne(VinculoTicketProyecto::class)->whereNotNull('ticket_activo_id');
    }

    /** B-13: asociaciones (vigente y retiradas) con órdenes generales o preventivas. */
    public function vinculosOrden(): HasMany
    {
        return $this->hasMany(VinculoTicketOrden::class);
    }

    public function ordenVigente(): HasOne
    {
        return $this->hasOne(VinculoTicketOrden::class)->whereNotNull('ticket_activo_id');
    }

    public function resoluciones(): HasMany
    {
        return $this->hasMany(ResolucionTicket::class);
    }

    public function verificaciones(): HasMany
    {
        return $this->hasMany(VerificacionTicket::class);
    }

    /** B-28: solicitudes de rectificación de verificaciones de este ticket. */
    public function rectificaciones(): HasMany
    {
        return $this->hasMany(RectificacionVerificacionTicket::class);
    }

    /** B-19/B-28: ciclos de reapertura registrados (identidad, fecha, origen, actor y cierre reabierto). */
    public function reaperturas(): HasMany
    {
        return $this->hasMany(ReaperturaTicket::class);
    }

    /** B-19 (D-07 §4.2): ticket cerrado al que el solicitante vinculó este reporte nuevo. */
    public function ticketAnterior(): BelongsTo
    {
        return $this->belongsTo(Ticket::class, 'ticket_anterior_id');
    }

    public function ticketsPosteriores(): HasMany
    {
        return $this->hasMany(Ticket::class, 'ticket_anterior_id');
    }

    /** Encuesta de satisfacción del solicitante (una por ticket). */
    public function encuesta(): HasOne
    {
        return $this->hasOne(EncuestaTicket::class);
    }

    public function scopeVisiblePara(Builder $query, User $actor): void
    {
        if (! $actor->tienePermiso('tickets.consultar')) {
            $query->whereRaw('1 = 0');
        } elseif ($actor->rolDefinido() !== Rol::Administrador) {
            $query->whereHas('proceso', fn (Builder $p) => $p->visiblePara($actor));
            if ($actor->rolDefinido() === Rol::Operador) {
                $query->where(fn (Builder $q) => $q->where('creado_por_id', $actor->id)->orWhere('responsable_id', $actor->id));
            }
        }
    }
}
