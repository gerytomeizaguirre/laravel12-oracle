<?php

namespace App\Models;

use App\Enums\TipoDocumentoActivo;
use App\Support\Zona;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Documento privado de un activo (garantía, manual, ficha técnica…). Se retira con motivo; nunca se borra. */
class DocumentoActivo extends Model
{
    protected $table = 'documentos_activo';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['tipo' => TipoDocumentoActivo::class, 'vence' => 'date', 'retirado_at' => 'datetime', 'tamano' => 'integer'];
    }

    /** @return BelongsTo<Activo, $this> */
    public function activo(): BelongsTo
    {
        return $this->belongsTo(Activo::class);
    }

    /** @return BelongsTo<User, $this> */
    public function subidoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'subido_por_id');
    }

    /** @return BelongsTo<User, $this> */
    public function retiradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'retirado_por_id');
    }

    /** @param  Builder<DocumentoActivo>  $consulta */
    public function scopeVigentes(Builder $consulta): void
    {
        $consulta->whereNull('documentos_activo.retirado_at');
    }

    public function vencido(): bool
    {
        return $this->vence !== null && $this->vence->toDateString() < now(Zona::ZONA)->toDateString();
    }

    public function porVencer(int $dias = 60): bool
    {
        return $this->vence !== null && ! $this->vencido() && $this->vence->toDateString() <= now(Zona::ZONA)->addDays($dias)->toDateString();
    }
}
