<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Evidencia privada: el archivo está en el disco privado con nombre generado y solo se entrega
 * mediante una descarga autorizada. No se edita ni se elimina desde la aplicación.
 */
class Evidencia extends Model
{
    /** Disco privado configurable (config/filesystems.php): su raíz puede estar fuera del release. */
    public const DISCO = 'privado';

    /** Propuesta MVP pendiente de ratificar con negocio: JPG, PNG y PDF hasta 10 MB. */
    public const EXTENSIONES = ['jpg', 'jpeg', 'png', 'pdf'];

    public const MIMES = ['image/jpeg', 'image/png', 'application/pdf'];

    public const TAMANO_MAXIMO_KB = 10240;

    protected $table = 'evidencias';

    public const UPDATED_AT = null;

    protected $fillable = [];

    protected $hidden = ['ruta'];

    protected function casts(): array
    {
        return ['tamano' => 'integer', 'numero_version' => 'integer'];
    }

    /** @return BelongsTo<Actividad, $this> */
    public function actividad(): BelongsTo
    {
        return $this->belongsTo(Actividad::class, 'actividad_id');
    }

    /** @return BelongsTo<User, $this> */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function tamanoLegible(): string
    {
        return $this->tamano >= 1048576
            ? number_format($this->tamano / 1048576, 1, ',', '.').' MB'
            : max(1, (int) round($this->tamano / 1024)).' KB';
    }

    public function esImagen(): bool
    {
        return str_starts_with($this->mime, 'image/');
    }
}
