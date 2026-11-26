<?php

namespace App\Models;

use App\Enums\TipoMovimientoReserva;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * M9.3: entrega o devolución registrada de una reserva. Historial verificable: la aplicación no edita
 * ni elimina movimientos. `actor` registra (en una devolución, quien la recibe); `responsable` es el
 * receptor de la entrega o quien devuelve. El instante es siempre el del servidor.
 */
class MovimientoReserva extends Model
{
    protected $table = 'movimientos_reserva';

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'tipo' => TipoMovimientoReserva::class,
            'cantidad' => 'integer',
            'pendiente_despues' => 'integer',
            'ocurrido_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Reserva, $this> */
    public function reserva(): BelongsTo
    {
        return $this->belongsTo(Reserva::class, 'reserva_id');
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /** @return BelongsTo<User, $this> */
    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_id');
    }
}
