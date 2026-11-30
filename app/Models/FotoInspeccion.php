<?php

namespace App\Models;

use App\Models\Concerns\RegistroInmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Fase 5 (mejora 2): foto privada de una inspección (JPG o PNG, nombre generado, descarga autorizada). */
class FotoInspeccion extends Model
{
    use RegistroInmutable;

    protected $table = 'fotos_inspeccion';

    protected $guarded = ['*'];

    protected $hidden = ['ruta'];

    /** @return BelongsTo<Inspeccion, $this> */
    public function inspeccion(): BelongsTo
    {
        return $this->belongsTo(Inspeccion::class);
    }

    /** @return BelongsTo<RespuestaInspeccion, $this> */
    public function respuesta(): BelongsTo
    {
        return $this->belongsTo(RespuestaInspeccion::class, 'respuesta_inspeccion_id');
    }
}
