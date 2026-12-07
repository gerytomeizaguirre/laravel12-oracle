<?php

namespace App\Models;

use App\Enums\TipoProveedor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class Proveedor extends Model
{
    /** Ajuste del asesor: proveedores (compras de materiales) y contratistas (proyectos y tareas) se registran por separado. */
    public const PROVEEDOR = 'proveedor';

    public const CONTRATISTA = 'contratista';

    public const CLASES = [self::PROVEEDOR => 'Proveedor', self::CONTRATISTA => 'Contratista'];

    public function scopeProveedores($consulta)
    {
        return $consulta->where('clase', self::PROVEEDOR);
    }

    public function scopeContratistas($consulta)
    {
        return $consulta->where('clase', self::CONTRATISTA);
    }

    public function esContratista(): bool
    {
        return $this->clase === self::CONTRATISTA;
    }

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
        static::deleting(fn () => throw new LogicException('El proveedor conserva su historial.'));
    }

    protected function casts(): array
    {
        // B-31 (D-06 §2.3): tipo explícito; null en los proveedores anteriores a D-06, sin deducirlo.
        return ['activo' => 'boolean', 'version' => 'integer', 'tipo' => TipoProveedor::class];
    }

    public function documentos(): HasMany
    {
        return $this->hasMany(DocumentoProveedor::class);
    }

    public function versiones(): HasMany
    {
        return $this->hasMany(VersionProveedor::class);
    }

    /** Versión reducida: nombre para mostrar (comercial o, si no tiene, la razón social). */
    public function getNombreAttribute(): string
    {
        return (string) ($this->nombre_comercial ?: $this->razon_social);
    }
}
