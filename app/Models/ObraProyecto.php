<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Datos de obra de un proyecto de construcción: ubicación prevista e infraestructura resultante (única). */
class ObraProyecto extends Model
{
    protected $table = 'obras_proyecto';

    protected $fillable = [];

    public function proyecto(): BelongsTo
    {
        return $this->belongsTo(Proyecto::class);
    }

    public function infraestructura(): BelongsTo
    {
        return $this->belongsTo(InfraestructuraCritica::class, 'infraestructura_creada_id');
    }

    /** Fila de obra del proyecto, bloqueada para escritura (la crea si no existe). */
    public static function paraEscritura(Proyecto $proyecto): self
    {
        $obra = self::query()->where('proyecto_id', $proyecto->id)->lockForUpdate()->first();
        if (! $obra) {
            $obra = new self;
            $obra->forceFill(['proyecto_id' => $proyecto->id])->save();
        }

        return $obra;
    }
}
