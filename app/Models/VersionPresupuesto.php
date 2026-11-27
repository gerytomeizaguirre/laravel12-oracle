<?php

namespace App\Models;

use App\Enums\EstadoVersionPresupuesto;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** M10.1 (RF-080): versión numerada de un presupuesto con sus partidas; inmutable salvo en borrador. */
class VersionPresupuesto extends Model
{
    protected $table = 'versiones_presupuesto';

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'estado' => EstadoVersionPresupuesto::class,
            'numero' => 'integer',
            'total_estimado' => 'decimal:2',
            'presentada_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Presupuesto, $this> */
    public function presupuesto(): BelongsTo
    {
        return $this->belongsTo(Presupuesto::class, 'presupuesto_id');
    }

    /** @return HasMany<PartidaPresupuesto, $this> */
    public function partidas(): HasMany
    {
        return $this->hasMany(PartidaPresupuesto::class, 'version_presupuesto_id')->orderBy('orden')->orderBy('id');
    }

    /** @return BelongsTo<SolicitudAutorizacion, $this> */
    public function solicitud(): BelongsTo
    {
        return $this->belongsTo(SolicitudAutorizacion::class, 'solicitud_autorizacion_id');
    }

    /** @return BelongsTo<VersionPresupuesto, $this> */
    public function versionBase(): BelongsTo
    {
        return $this->belongsTo(self::class, 'version_base_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creadaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creada_por_id');
    }

    /** @return BelongsTo<User, $this> */
    public function presentadaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'presentada_por_id');
    }

    public function editable(): bool
    {
        return $this->estado === EstadoVersionPresupuesto::Borrador;
    }
}
