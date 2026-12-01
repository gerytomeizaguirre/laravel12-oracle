<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * B-13: asociación explícita de un ticket con una orden general o preventiva (misma vigencia que M8.5). El tipo de
 * orden se guarda al asociar; la retirada conserva la fila con motivo y nunca se borra.
 */
class VinculoTicketOrden extends Model
{
    public const GENERAL = 'general';

    public const PREVENTIVA = 'preventiva';

    protected $table = 'vinculos_ticket_orden';

    protected $fillable = [];

    protected static function booted(): void
    {
        static::updating(function (self $vinculo): void {
            if ($vinculo->isDirty(['ticket_id', 'operacion_id', 'tipo_orden', 'token_envio', 'vinculado_por_id', 'vinculado_at', 'motivo', 'created_at'])) {
                throw new LogicException('El origen y los datos históricos de la asociación son permanentes.');
            }
            if ($vinculo->getRawOriginal('retirado_at') !== null) {
                throw new LogicException('Una asociación retirada no puede modificarse.');
            }
        });
        static::deleting(fn () => throw new LogicException('Las asociaciones se conservan para su historial.'));
    }

    protected function casts(): array
    {
        return ['vinculado_at' => 'datetime', 'retirado_at' => 'datetime'];
    }

    public static function etiquetaTipo(string $tipo): string
    {
        return $tipo === self::PREVENTIVA ? 'Orden preventiva' : 'Orden general';
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function operacion(): BelongsTo
    {
        return $this->belongsTo(Operacion::class);
    }

    public function vinculadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'vinculado_por_id');
    }

    public function retiradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'retirado_por_id');
    }
}
