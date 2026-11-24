<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Condición que determina que el trabajo de una versión se realizó correctamente. Es definición,
 * no ejecución: no sustituye a `tareas` (M5). Una ejecución futura copiará estos criterios.
 */
class CriterioCumplimiento extends Model
{
    protected $table = 'criterios_version_actividad';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['orden' => 'integer', 'obligatorio' => 'boolean'];
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(VersionCatalogoActividad::class, 'version_id');
    }
}
