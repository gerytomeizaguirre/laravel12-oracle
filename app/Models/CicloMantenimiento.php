<?php

namespace App\Models;

use App\Enums\EstadoCicloMantenimiento;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * D-08 §3.1–3.2: referencia de uso de un plan. El ciclo 1 parte de la lectura inicial aprobada por el gestor; cada
 * intervención conforme cierra el ciclo y abre el siguiente con su lectura. Crear una orden no reinicia el ciclo.
 */
class CicloMantenimiento extends Model
{
    protected $table = 'ciclos_mantenimiento';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'estado' => EstadoCicloMantenimiento::class,
            'numero' => 'integer',
            'referencia_equivalente' => 'decimal:3',
            'fecha_base' => 'date',
            'aprobada_at' => 'datetime',
            'cerrado_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<PlanMantenimiento, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(PlanMantenimiento::class, 'plan_mantenimiento_id');
    }

    /** @return BelongsTo<LecturaMedidor, $this> */
    public function lecturaReferencia(): BelongsTo
    {
        return $this->belongsTo(LecturaMedidor::class, 'lectura_referencia_id');
    }

    /** @return BelongsTo<Medidor, $this> */
    public function medidor(): BelongsTo
    {
        return $this->belongsTo(Medidor::class);
    }

    /** @return BelongsTo<User, $this> */
    public function aprobadaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'aprobada_por_id');
    }

    /** @return HasMany<OcurrenciaMantenimiento, $this> */
    public function ocurrencias(): HasMany
    {
        return $this->hasMany(OcurrenciaMantenimiento::class, 'ciclo_mantenimiento_id');
    }
}
