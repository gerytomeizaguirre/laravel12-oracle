<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Fase 5 (D-09): identificador QR opaco de un activo o un recurso. Identifica; nunca concede acceso (la ficha se
 * abre solo si su Policy lo permite). Un invalidado deja de resolver y se conserva con autor, fecha y motivo.
 */
class CodigoQr extends Model
{
    public const VIGENTE = 'vigente';

    public const INVALIDADO = 'invalidado';

    protected $table = 'codigos_qr';

    protected $fillable = [];

    protected $hidden = ['token'];

    protected static function booted(): void
    {
        static::updating(function (CodigoQr $codigo) {
            if ($codigo->isDirty(['token', 'activo_id', 'recurso_id', 'generado_por_id', 'created_at'])
                || $codigo->getRawOriginal('estado') === self::INVALIDADO) {
                throw new LogicException('El identificador, su ficha y su autor son permanentes; un QR invalidado no se reactiva.');
            }
        });
        static::deleting(fn () => throw new LogicException('Los códigos QR se conservan para su historial.'));
    }

    protected function casts(): array
    {
        return ['invalidado_at' => 'datetime'];
    }

    public function activo(): BelongsTo
    {
        return $this->belongsTo(Activo::class);
    }

    public function recurso(): BelongsTo
    {
        return $this->belongsTo(Recurso::class);
    }

    public function generadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generado_por_id');
    }

    public function invalidadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invalidado_por_id');
    }

    public function vigente(): bool
    {
        return $this->estado === self::VIGENTE;
    }

    /** Ficha identificada (activo o recurso). */
    public function ficha(): Activo|Recurso
    {
        return $this->activo_id !== null ? $this->activo : $this->recurso;
    }

    public static function clave(Activo|Recurso $ficha): string
    {
        return ($ficha instanceof Activo ? 'activo' : 'recurso').':'.$ficha->id;
    }

    /** Identificador para la etiqueta: solo se expone a quien puede gestionar el QR (vista de etiqueta). */
    public function tokenParaEtiqueta(): string
    {
        return (string) $this->getRawOriginal('token');
    }
}
