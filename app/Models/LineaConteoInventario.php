<?php

namespace App\Models;

use App\Support\Inventario\Cantidades;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Inventario, etapa 2: material de un conteo con la existencia del sistema al abrirlo y la cantidad contada. */
class LineaConteoInventario extends Model
{
    protected $table = 'lineas_conteo_inventario';

    public $timestamps = false;

    protected $fillable = [];

    /** @return BelongsTo<Material, $this> */
    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class, 'material_id');
    }

    /** @return BelongsTo<MovimientoMaterial, $this> */
    public function movimiento(): BelongsTo
    {
        return $this->belongsTo(MovimientoMaterial::class, 'movimiento_material_id');
    }

    /** Contado − sistema (positivo: sobrante; negativo: faltante), o null si aún no se contó. */
    public function diferencia(): ?string
    {
        return $this->cantidad_contada === null ? null : Cantidades::restar($this->cantidad_contada, $this->existencia_sistema);
    }
}
