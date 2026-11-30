<?php

namespace App\Models;

use App\Enums\EstadoReserva;
use App\Enums\Rol;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\ReservaFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Reserva de un recurso para una operación (y, opcionalmente, una de sus actividades) durante el
 * período [inicio, fin), guardado en UTC. La entrega efectiva («en uso») reutiliza la misma fila.
 */
class Reserva extends Model
{
    /** @use HasFactory<ReservaFactory> */
    use HasFactory;

    protected $table = 'reservas_recursos';

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'estado' => EstadoReserva::class,
            'cantidad' => 'integer',
            'cantidad_devuelta' => 'integer',
            'inicio' => 'immutable_datetime',
            'fin' => 'immutable_datetime',
            'activada_at' => 'immutable_datetime',
            'liberada_at' => 'immutable_datetime',
            'cancelada_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Recurso, $this> */
    public function recurso(): BelongsTo
    {
        return $this->belongsTo(Recurso::class, 'recurso_id');
    }

    /** @return BelongsTo<Operacion, $this> */
    public function operacion(): BelongsTo
    {
        return $this->belongsTo(Operacion::class, 'operacion_id');
    }

    /** @return BelongsTo<Actividad, $this> */
    public function actividad(): BelongsTo
    {
        return $this->belongsTo(Actividad::class, 'actividad_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por_id');
    }

    /** @return BelongsTo<User, $this> */
    public function activadaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'activada_por_id');
    }

    /** @return BelongsTo<User, $this> */
    public function liberadaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'liberada_por_id');
    }

    /** @return BelongsTo<User, $this> */
    public function canceladaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelada_por_id');
    }

    /** M9.3: entregas y devoluciones registradas, en orden. @return HasMany<MovimientoReserva, $this> */
    public function movimientos(): HasMany
    {
        return $this->hasMany(MovimientoReserva::class, 'reserva_id')->orderBy('id');
    }

    /** M9.3: unidades entregadas y aún no devueltas (0 si no está en uso). */
    public function cantidadPendiente(): int
    {
        return $this->estado === EstadoReserva::EnUso ? max(0, (int) $this->cantidad - (int) $this->cantidad_devuelta) : 0;
    }

    /** M9.3: hay devoluciones parciales registradas y quedan unidades por devolver. */
    public function devolucionParcial(): bool
    {
        return $this->estado === EstadoReserva::EnUso && (int) $this->cantidad_devuelta > 0;
    }

    /**
     * M9.3: tramos de ocupación [desde, hasta, cantidad].
     * - Reservada, o en uso dentro de su período: la cantidad comprometida completa durante [inicio, fin), aunque ya
     *   haya devoluciones parciales (criterio conservador: el compromiso del período se mantiene hasta su fin o hasta
     *   la devolución total, y una devolución nunca habilita una nueva entrega).
     * - Uso vencido: además, desde el fin y sin término, solo las unidades físicamente pendientes.
     *
     * @return list<array{0: CarbonImmutable, 1: CarbonImmutable, 2: int}>
     */
    public function tramosOcupados(CarbonInterface $ahora): array
    {
        $tramos = [[$this->inicio, $this->fin, (int) $this->cantidad]];
        if ($this->usoVencido($ahora)) {
            $tramos[] = [$this->fin, CarbonImmutable::instance($ahora)->addYears(1000), $this->cantidadPendiente()];
        }

        return $tramos;
    }

    /**
     * Administrador: todas; Auditor: recurso y orden de procesos asignados; Supervisor: las de recursos de sus
     * áreas o de operaciones de su alcance; Operador, las vinculadas a actividades de las que es responsable.
     */
    public function scopeVisiblePara(Builder $consulta, User $usuario): void
    {
        $rol = $usuario->tienePermiso('recursos.consultar') ? $usuario->rolDefinido() : null;

        match ($rol) {
            Rol::Administrador => null,
            Rol::Auditor => $consulta
                ->whereIn($this->qualifyColumn('recurso_id'), Recurso::query()->visiblePara($usuario)->select('recursos.id'))
                ->whereIn($this->qualifyColumn('operacion_id'), Operacion::query()->visiblePara($usuario)->select('operaciones.id')),
            Rol::Supervisor => $consulta->where(fn (Builder $q) => $q
                ->whereIn($this->qualifyColumn('recurso_id'), Recurso::query()->select('id')->whereIn('area_id', $usuario->idsAreasSupervisadas() ?: [0]))
                ->orWhereIn($this->qualifyColumn('operacion_id'), Operacion::query()->visiblePara($usuario)->select('operaciones.id'))),
            Rol::Operador => $consulta->whereIn($this->qualifyColumn('actividad_id'), Actividad::query()->select('id')->where('responsable_id', $usuario->id)),
            default => $consulta->whereRaw('1 = 0'),
        };
    }

    public function scopeVigentes(Builder $consulta): void
    {
        $consulta->whereIn($this->qualifyColumn('estado'), EstadoReserva::valoresVigentes());
    }

    /**
     * Intervalo que ocupa realmente. Reservada: [inicio, fin). En uso dentro de su período: [inicio, fin).
     * Uso vencido sin liberar: sigue ocupando sin fecha de término hasta su liberación efectiva, de modo
     * que bloquea también los períodos futuros (se representa con un fin muy lejano).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function intervaloOcupado(CarbonInterface $ahora): array
    {
        return [$this->inicio, $this->usoVencido($ahora) ? CarbonImmutable::instance($ahora)->addYears(1000) : $this->fin];
    }

    /** Uso vencido: entregada y con fin pasado sin liberación. */
    public function usoVencido(?CarbonInterface $ahora = null): bool
    {
        return $this->estado === EstadoReserva::EnUso && $this->fin->lte($ahora ?? now());
    }

    /** Reserva no entregada cuyo período ya terminó: debe cancelarse para cerrar la operación. */
    public function vencidaSinEntrega(?CarbonInterface $ahora = null): bool
    {
        return $this->estado === EstadoReserva::Reservada && $this->fin->lte($ahora ?? now());
    }

    /**
     * Fechas de calendario (operación o actividad) como instantes UTC: desde las 00:00 del primer día
     * hasta las 00:00 del día siguiente al último, en la zona de presentación.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function limitesDeFechas(string $desde, string $hasta): array
    {
        return [
            CarbonImmutable::createFromFormat('!Y-m-d', $desde, Operacion::ZONA)->utc(),
            CarbonImmutable::createFromFormat('!Y-m-d', $hasta, Operacion::ZONA)->addDay()->utc(),
        ];
    }

    public function periodoLocal(): string
    {
        $zona = Operacion::ZONA;
        $inicio = $this->inicio->timezone($zona);
        $fin = $this->fin->timezone($zona);

        return $inicio->format('d/m/Y H:i').' – '.($inicio->isSameDay($fin) ? $fin->format('H:i') : $fin->format('d/m/Y H:i'));
    }
}
