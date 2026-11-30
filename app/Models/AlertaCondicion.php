<?php

namespace App\Models;

use App\Enums\CondicionAlerta;
use App\Enums\EstadoAlertaCondicion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** D-08 §3.3: alerta interna de condición. Informativa: no crea órdenes, tickets ni cambia el estado técnico. */
class AlertaCondicion extends Model
{
    protected $table = 'alertas_condicion';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'condicion' => CondicionAlerta::class,
            'estado' => EstadoAlertaCondicion::class,
            'valor' => 'decimal:3',
            'umbral' => 'decimal:3',
            'medido_at' => 'datetime',
            'decidida_at' => 'datetime',
            'lecturas_asociadas' => 'integer',
        ];
    }

    /** @return BelongsTo<Medidor, $this> */
    public function medidor(): BelongsTo
    {
        return $this->belongsTo(Medidor::class);
    }

    /** @return BelongsTo<Activo, $this> */
    public function activoMedido(): BelongsTo
    {
        return $this->belongsTo(Activo::class, 'activo_id');
    }

    /** @return BelongsTo<VariableMedicion, $this> */
    public function variable(): BelongsTo
    {
        return $this->belongsTo(VariableMedicion::class, 'variable_medicion_id');
    }

    /** @return BelongsTo<LecturaMedidor, $this> */
    public function lectura(): BelongsTo
    {
        return $this->belongsTo(LecturaMedidor::class, 'lectura_medidor_id');
    }

    /** @return BelongsTo<User, $this> */
    public function decididaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decidida_por_id');
    }

    /** @return BelongsTo<Ticket, $this> */
    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    /** @return BelongsTo<Operacion, $this> */
    public function operacion(): BelongsTo
    {
        return $this->belongsTo(Operacion::class);
    }

    /** @return HasMany<SeguimientoAlertaCondicion, $this> */
    public function seguimientos(): HasMany
    {
        return $this->hasMany(SeguimientoAlertaCondicion::class);
    }
}
