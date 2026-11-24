<?php

namespace App\Models;

use App\Enums\EstadoOperacion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Registro histórico de un cambio de estado; no se edita ni se elimina desde la aplicación. */
class OperacionTransicion extends Model
{
    protected $table = 'operacion_transiciones';

    public const UPDATED_AT = null;

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'estado_anterior' => EstadoOperacion::class,
            'estado_nuevo' => EstadoOperacion::class,
        ];
    }

    /** @return BelongsTo<Operacion, $this> */
    public function operacion(): BelongsTo
    {
        return $this->belongsTo(Operacion::class, 'operacion_id');
    }

    /** @return BelongsTo<User, $this> */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
