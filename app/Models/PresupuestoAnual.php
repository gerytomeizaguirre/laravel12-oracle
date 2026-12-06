<?php

namespace App\Models;

use App\Enums\TipoMovimientoPresupuesto;
use App\Support\Presupuestos\Dinero;
use App\Support\Zona;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Organización → Presupuesto anual → Distribución porcentual por áreas → Proyectos y mantenimientos. */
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
        return $this->hasMany(AsignacionPresupuestoArea::class);
    }

    public function movimientos(): HasMany
    {
        return $this->hasMany(MovimientoPresupuesto::class);
    }

    public function historial(): HasMany
    {
        return $this->hasMany(HistorialAsignacionPresupuesto::class)->orderByDesc('id');
    }

    /** Montos en centavos (enteros) para no acumular errores de coma flotante. */
    public static function centavos(string|float|int|null $monto): int
    {
        return (int) round(((float) $monto) * 100);
    }

    public function porcentajeAsignado(): float
    {
        return round((float) $this->asignaciones->sum(fn ($a) => (float) $a->porcentaje), 2);
    }

    public function montoArea(AsignacionPresupuestoArea $asignacion): int
    {
        return (int) round(self::centavos($this->monto_total) * ((float) $asignacion->porcentaje) / 100);
    }

    /**
     * Balance por área en centavos: asignado, comprometido pendiente, ejecutado, ingresos y disponible.
     * Un gasto que liquida un compromiso (compromiso_origen_id) lo sustituye: el compromiso deja de contar como
     * pendiente y el monto no se descuenta dos veces.
     *
     * @return array{asignado:int, comprometido:int, ejecutado:int, ingresos:int, disponible:int}
     */
    /** Año anterior al actual (calendario de la organización): solo consulta. */
    public function esHistorico(): bool
    {
        return (int) $this->anio < (int) now(Zona::ZONA)->year;
    }

    /** Lo que se puede retirar de un área sin tocar compromisos, gastos ni historial: su saldo disponible (≥ 0). */
    public function retirableArea(int $areaId): int
    {
        return max(0, $this->balanceArea($areaId)['disponible']);
    }

    public function balanceArea(int $areaId): array
    {
        $asignacion = $this->asignaciones->firstWhere('area_id', $areaId);
        $asignado = $asignacion ? $this->montoArea($asignacion) : 0;
        $movimientos = $this->movimientos->where('area_id', $areaId);
        $suma = fn (TipoMovimientoPresupuesto $tipo) => $movimientos->where('tipo', $tipo)->sum(fn ($m) => self::centavos($m->monto));
        // Gastos y liberaciones que cierran un compromiso; la liberación no es gasto, solo devuelve su saldo.
        $liquidados = $movimientos->whereIn('tipo', [TipoMovimientoPresupuesto::Gasto, TipoMovimientoPresupuesto::Liberacion])->whereNotNull('compromiso_origen_id')
            ->groupBy('compromiso_origen_id')->map(fn ($g) => $g->sum(fn ($m) => self::centavos($m->monto)));
        $comprometido = $movimientos->where('tipo', TipoMovimientoPresupuesto::Compromiso)
            ->sum(fn ($c) => max(0, self::centavos($c->monto) - (int) ($liquidados[$c->id] ?? 0)));
        $ejecutado = $suma(TipoMovimientoPresupuesto::Gasto);
        $ingresos = $suma(TipoMovimientoPresupuesto::Ingreso);
        $reasignado = $suma(TipoMovimientoPresupuesto::Reasignacion);

        return ['asignado' => $asignado + $reasignado, 'comprometido' => $comprometido, 'ejecutado' => $ejecutado, 'ingresos' => $ingresos,
            'disponible' => $asignado + $reasignado + $ingresos - $comprometido - $ejecutado];
    }

    public static function formato(int $centavos, ?Moneda $moneda = null): string
    {
        $simbolo = Dinero::simbolo($moneda?->codigo);

        return trim($simbolo.' '.number_format($centavos / 100, 2, '.', ','));
    }
}
