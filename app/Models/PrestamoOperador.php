<?php

namespace App\Models;

use App\Casts\FechaCalendario;
use App\Enums\EstadoPrestamo;
use App\Support\Organizacion\AlcanceInfraestructura;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Préstamo temporal y exclusivo de un operador a otra infraestructura para un mantenimiento o proyecto. Lo solicita
 * el Supervisor de destino y lo autoriza el de origen; está vigente entre inicio y fin (fechas civiles) y vence solo.
 * Una prórroga solicitada queda en prorroga_hasta hasta que el Supervisor de origen la decide.
 */
class PrestamoOperador extends Model
{
    protected $table = 'prestamos_operador';

    protected $fillable = [];

    protected function casts(): array
    {
        // Fechas civiles «AAAA-MM-DD» (sin hora): las comparaciones con hoy son exactas.
        return ['estado' => EstadoPrestamo::class, 'inicio' => FechaCalendario::class, 'fin' => FechaCalendario::class, 'prorroga_hasta' => FechaCalendario::class,
            'decidido_at' => 'datetime', 'finalizado_at' => 'datetime'];
    }

    public function operador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'operador_id');
    }

    public function origen(): BelongsTo
    {
        return $this->belongsTo(InfraestructuraCritica::class, 'origen_id');
    }

    public function destino(): BelongsTo
    {
        return $this->belongsTo(InfraestructuraCritica::class, 'destino_id');
    }

    public function mantenimiento(): BelongsTo
    {
        return $this->belongsTo(Mantenimiento::class);
    }

    public function proyectoInfraestructura(): BelongsTo
    {
        return $this->belongsTo(ProyectoInfraestructura::class, 'proyecto_infraestructura_id');
    }

    /** Autorizados cuyo período incluye hoy (fecha civil de la organización). */
    public function scopeVigentes(Builder $consulta): void
    {
        $hoy = AlcanceInfraestructura::hoy();
        $consulta->where('estado', EstadoPrestamo::Autorizado->value)->where('inicio', '<=', $hoy)->where('fin', '>=', $hoy);
    }

    /** Solicitados o autorizados que aún no vencen: ocupan al operador y no pueden solaparse con otro préstamo. */
    public function scopeAbiertos(Builder $consulta): void
    {
        $consulta->whereIn('estado', [EstadoPrestamo::Solicitado->value, EstadoPrestamo::Autorizado->value])
            ->where('fin', '>=', AlcanceInfraestructura::hoy());
    }

    public function vigente(): bool
    {
        $hoy = AlcanceInfraestructura::hoy();

        return $this->estado === EstadoPrestamo::Autorizado && $this->inicio->toDateString() <= $hoy && $this->fin->toDateString() >= $hoy;
    }

    /** Estado para mostrar: un autorizado cuyo fin ya pasó figura como finalizado aunque nadie lo haya cerrado. */
    public function estadoVisible(): EstadoPrestamo
    {
        return $this->estado === EstadoPrestamo::Autorizado && $this->fin->toDateString() < AlcanceInfraestructura::hoy()
            ? EstadoPrestamo::Finalizado : $this->estado;
    }
}
