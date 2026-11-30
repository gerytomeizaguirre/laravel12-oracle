<?php

namespace App\Models;

use App\Enums\ActoDesignacion;
use App\Enums\CausaRevocacionDesignacion;
use App\Enums\FacultadEconomica;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * D-04 §2.4: designación nominal con sus parámetros originales. Nunca se sobrescribe ni se reactiva (D11): una nueva
 * designación del mismo alcance es otra fila. Sin asignación masiva: solo la Action escribe con forceFill.
 */
class DesignacionEconomica extends Model
{
    protected $table = 'designaciones_economicas';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'facultad' => FacultadEconomica::class,
            'acto_tipo' => ActoDesignacion::class,
            'causa_revocacion' => CausaRevocacionDesignacion::class,
            'excepcional' => 'boolean',
            'activa' => 'boolean',
            'acto_id' => 'integer',
            'acto_version' => 'integer',
            'vigente_desde' => 'datetime',
            'vigente_hasta' => 'datetime',
            'revocada_at' => 'datetime',
        ];
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function eventos(): HasMany
    {
        return $this->hasMany(EventoDesignacionEconomica::class);
    }
}
