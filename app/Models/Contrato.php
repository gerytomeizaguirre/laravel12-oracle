<?php

namespace App\Models;

use App\Enums\EstadoContrato;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class Contrato extends Model
{
    protected $table = 'contratos';

    protected $fillable = [];

    protected static function booted(): void
    {
        static::updating(function (self $contrato): void {
            if (($contrato->isDirty('codigo') && $contrato->getRawOriginal('codigo') !== null)
                || $contrato->isDirty(['token_envio', 'proyecto_id', 'creado_por_id', 'created_at'])) {
                throw new LogicException('El código, proyecto y autor del contrato son permanentes.');
            }
        });
        static::deleting(fn () => throw new LogicException('Los contratos se conservan para su historial.'));
    }

    protected function casts(): array
    {
        return [
            'estado' => EstadoContrato::class,
            'fecha_formalizacion' => 'date', 'fecha_inicio' => 'date', 'fecha_vencimiento' => 'date',
            'formalizado_at' => 'datetime', 'version' => 'integer', 'valor' => 'decimal:2',
        ];
    }

    public function proyecto(): BelongsTo
    {
        return $this->belongsTo(Proyecto::class);
    }

    public function proveedores(): BelongsToMany
    {
        return $this->belongsToMany(Proveedor::class, 'contrato_partes')->withPivot('created_at');
    }

    public function versiones(): HasMany
    {
        return $this->hasMany(VersionContrato::class);
    }

    public function documentos(): HasMany
    {
        return $this->hasMany(DocumentoContrato::class);
    }

    public function vigencia(): string
    {
        if ($this->estado !== EstadoContrato::Formalizado) {
            return $this->estado->etiqueta();
        }
        $hoy = Operacion::hoy();

        return $this->fecha_vencimiento->toDateString() < $hoy ? 'Vencido'
            : ($this->fecha_inicio->toDateString() > $hoy ? 'Por iniciar' : 'Vigente');
    }
}
