<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Plan v4 (C-8): horas extra de una persona en un día (calculadas de sus tramos) y su autorización. */
class HoraExtra extends Model
{
    public const POR_AUTORIZAR = 'por_autorizar';

    public const APROBADA = 'aprobada';

    public const RECHAZADA = 'rechazada';

    public const ESTADOS = [self::POR_AUTORIZAR => 'Por autorizar', self::APROBADA => 'Aprobada', self::RECHAZADA => 'Rechazada'];

    protected $table = 'horas_extra';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['fecha' => 'date', 'horas_trabajadas' => 'decimal:2', 'horas_extra' => 'decimal:2', 'horas_excedidas' => 'decimal:2', 'decidido_at' => 'datetime'];
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function decididoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decidido_por_id');
    }
}
