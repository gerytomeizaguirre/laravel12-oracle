<?php

namespace App\Models;

use App\Enums\EstadoReportePublico;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Reporte de falla enviado sin sesión desde el QR público de un activo. No crea mantenimientos por sí mismo. */
class ReportePublico extends Model
{
    protected $table = 'reportes_publicos';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['estado' => EstadoReportePublico::class, 'revisado_at' => 'datetime', 'verificado_at' => 'datetime'];
    }

    public function activo(): BelongsTo
    {
        return $this->belongsTo(Activo::class);
    }

    public function mantenimiento(): BelongsTo
    {
        return $this->belongsTo(Mantenimiento::class)->withTrashed();
    }

    public function revisadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revisado_por_id');
    }

    /** Mismo alcance que los mantenimientos del activo (procesos asignados; Supervisor además sus áreas). */
    /** Por atender: recibidos sin decidir y aceptados que aún no tienen su mantenimiento correctivo. */
    public function scopePorAtender(Builder $consulta): Builder
    {
        return $consulta->where(fn (Builder $q) => $q->where('estado', EstadoReportePublico::Recibido->value)
            ->orWhere(fn (Builder $a) => $a->where('estado', EstadoReportePublico::Aceptado->value)->whereNull('mantenimiento_id')));
    }

    public function scopeVisiblePara(Builder $consulta, User $actor): Builder
    {
        return $consulta->whereHas('activo', fn ($q) => $q->visiblePara($actor));
    }
}
