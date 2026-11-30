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
            'requiere_garantia' => 'boolean',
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

    public function verificacionesFirma(): HasMany
    {
        return $this->hasMany(VerificacionFirmaContrato::class);
    }

    /** M10.2: compromisos económicos vinculados (el valor nominal no se suma aparte). */
    public function compromisos(): HasMany
    {
        return $this->hasMany(CompromisoPresupuestario::class, 'contrato_id');
    }

    public function documentos(): HasMany
    {
        return $this->hasMany(DocumentoContrato::class);
    }

    public function garantias(): HasMany
    {
        return $this->hasMany(GarantiaContrato::class);
    }

    /**
     * Regla provisional M8.2 de acreditación documental: formalizado con fecha, vigente hoy, con partes todas activas y
     * documento de tipo contrato de la versión formalizada (la formalización publica la versión siguiente).
     */
    public function acreditado(): bool
    {
        $hoy = Operacion::hoy();
        $proveedores = $this->relationLoaded('proveedores') ? $this->proveedores : $this->proveedores()->get();

        return $this->estado === EstadoContrato::Formalizado && $this->fecha_formalizacion !== null
            && $this->fecha_inicio->toDateString() <= $hoy && $this->fecha_vencimiento->toDateString() >= $hoy
            && $proveedores->isNotEmpty() && $proveedores->every(fn (Proveedor $proveedor) => $proveedor->activo)
            && $this->documentos()->where('version_contrato', $this->version - 1)->where('tipo', 'contrato')->exists();
    }

    /** M8.3: un contrato terminado o cancelado no admite asignaciones nuevas; en borrador sí (se planifica antes de firmar). */
    public function admiteAsignaciones(): bool
    {
        return in_array($this->estado, [EstadoContrato::Borrador, EstadoContrato::Formalizado], true);
    }

    /** ¿Cubre la vigencia registrada el período [inicio, fin]? */
    public function cubre(string $inicio, string $fin): bool
    {
        return $this->fecha_inicio->toDateString() <= $inicio && $this->fecha_vencimiento->toDateString() >= $fin;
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
