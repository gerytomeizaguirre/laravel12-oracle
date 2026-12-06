<?php

namespace App\Models;

use App\Support\Presupuestos\Dinero;
use App\Support\Zona;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Presupuesto anual institucional → distribución por infraestructura (Finanzas) → mantenimientos, compras y proyectos. */
class PresupuestoAnual extends Model
{
    protected $table = 'presupuestos_anuales';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['anio' => 'integer', 'monto_total' => 'decimal:2', 'demostrativo' => 'boolean'];
    }

    public function moneda(): BelongsTo
    {
        return $this->belongsTo(Moneda::class);
    }

    public function asignaciones(): HasMany
    {
        return $this->hasMany(AsignacionPresupuestoInfraestructura::class);
    }

    public function movimientos(): HasMany
    {
        return $this->hasMany(MovimientoPresupuesto::class);
    }

    /** Montos en centavos (enteros) para no acumular errores de coma flotante. */
    public static function centavos(string|float|int|null $monto): int
    {
        return (int) round(((float) $monto) * 100);
    }

    /** Año anterior al actual (calendario de la organización): solo consulta. */
    public function esHistorico(): bool
    {
        return (int) $this->anio < (int) now(Zona::ZONA)->year;
    }

    public static function formato(int $centavos, ?Moneda $moneda = null): string
    {
        $simbolo = Dinero::simbolo($moneda?->codigo);

        return trim($simbolo.' '.number_format($centavos / 100, 2, '.', ','));
    }
}
