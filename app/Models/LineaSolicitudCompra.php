<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LineaSolicitudCompra extends Model
{
    protected $table = 'lineas_solicitud_compra';

    public $timestamps = false;

    protected $fillable = [];

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }
}
