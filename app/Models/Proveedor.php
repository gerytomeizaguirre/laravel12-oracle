<?php

namespace App\Models;

use App\Enums\TipoProveedor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class Proveedor extends Model
{
    protected $table = 'proveedores';

    protected $fillable = [];

    protected static function booted(): void
    {
        static::updating(function (self $proveedor): void {
            if (($proveedor->isDirty('codigo') && $proveedor->getRawOriginal('codigo') !== null)
                || $proveedor->isDirty(['token_envio', 'creado_por_id', 'created_at'])) {
                throw new LogicException('La identidad y el autor del proveedor son permanentes.');
            }
        });
        static::deleting(fn () => throw new LogicException('El proveedor conserva sus contratos históricos.'));
    }

    protected function casts(): array
    {
        // B-31 (D-06 §2.3): tipo explícito; null en los proveedores anteriores a D-06, sin deducirlo.
        return ['activo' => 'boolean', 'version' => 'integer', 'tipo' => TipoProveedor::class];
    }

    public function solicitudesHomologacion(): HasMany
    {
        return $this->hasMany(SolicitudHomologacion::class);
    }

    public function documentos(): HasMany
    {
        return $this->hasMany(DocumentoProveedor::class);
    }

    public function versiones(): HasMany
    {
        return $this->hasMany(VersionProveedor::class);
    }

    public function contratos(): BelongsToMany
    {
        return $this->belongsToMany(Contrato::class, 'contrato_partes')->withPivot('created_at');
    }
}
