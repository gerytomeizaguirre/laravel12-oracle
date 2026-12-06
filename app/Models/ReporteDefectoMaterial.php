<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Reporte de material defectuoso sobre un lote (abierto, liberado o confirmado). */
class ReporteDefectoMaterial extends Model
{
    public const ABIERTO = 'abierto';

    public const LIBERADO = 'liberado';

    public const CONFIRMADO = 'confirmado';

    protected $table = 'reportes_defecto_material';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['decidido_at' => 'datetime'];
    }

    public function lote(): BelongsTo
    {
        return $this->belongsTo(LoteMaterial::class, 'lote_material_id');
    }

    public function tarea(): BelongsTo
    {
        return $this->belongsTo(TareaTrabajo::class, 'tarea_trabajo_id')->withTrashed();
    }

    public function reportadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reportado_por_id');
    }

    public function decididoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decidido_por_id');
    }

    public function etiquetaEstado(): string
    {
        return match ($this->estado) {
            self::ABIERTO => 'Abierto (lote bloqueado)',
            self::LIBERADO => 'Liberado',
            self::CONFIRMADO => 'Defecto confirmado',
            default => $this->estado,
        };
    }
}
