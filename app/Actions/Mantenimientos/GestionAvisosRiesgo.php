<?php

namespace App\Actions\Mantenimientos;

use App\Enums\DisparadorMantenimiento;
use App\Enums\EstadoMantenimiento;
use App\Enums\Rol;
use App\Models\AvisoRiesgo;
use App\Models\Mantenimiento;
use App\Models\Medidor;
use App\Models\User;
use App\Support\Mantenimientos\PrediccionLecturas;
use App\Support\Organizacion\AlcanceInfraestructura;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Mantenimiento predictivo (versión reducida): el proceso en Python estima con regresión lineal cuándo un medidor
 * alcanzará su umbral; si ocurre dentro del horizonte, abre (o actualiza) un aviso de riesgo con la fecha estimada y
 * el nivel de confianza. La predicción nunca crea mantenimientos: el Supervisor decide programarlo o descartarlo.
 */
class GestionAvisosRiesgo
{
    public function __construct(private PrediccionLecturas $prediccion, private GestionMantenimientos $mantenimientos) {}

    /** @return array<string, mixed> resultado de la predicción */
    public function evaluar(Medidor $medidor): array
    {
        $resultado = $this->prediccion->evaluar($medidor);
        if (($resultado['estado'] ?? null) !== 'riesgo') {
            return $resultado;
        }
        $this->guardarAviso($medidor, $resultado);

        return $resultado;
    }

    /** Abre o actualiza el único aviso abierto del medidor con el resultado de la predicción. */
    private function guardarAviso(Medidor $medidor, array $resultado, ?string $nota = null): void
    {
        DB::transaction(function () use ($medidor, $resultado, $nota) {
            $aviso = AvisoRiesgo::query()->where('medidor_id', $medidor->id)->where('estado', AvisoRiesgo::ABIERTO)->lockForUpdate()->first()
                ?? (new AvisoRiesgo)->forceFill(['medidor_id' => $medidor->id, 'activo_id' => $medidor->activo_id, 'estado' => AvisoRiesgo::ABIERTO]);
            $aviso->forceFill(['umbral' => $resultado['umbral'], 'valor_umbral' => $resultado['valor_umbral'], 'fecha_estimada' => $resultado['fecha_estimada'],
                'dias_hasta' => $resultado['dias_hasta'], 'error_dias' => $resultado['error_dias'], 'r2' => $resultado['r2'],
                'confianza' => $resultado['confianza'], 'pendiente' => $resultado['pendiente'], 'observaciones' => $resultado['observaciones']]
                + ($nota !== null ? ['motivo' => mb_substr($nota, 0, 500)] : []))->save();
            if ($aviso->codigo === null) {
                $aviso->forceFill(['codigo' => sprintf('RIE-%06d', $aviso->id)])->save();
            }
        });
    }

    /**
     * Plan v4: planes preventivos por uso (o tiempo o uso) de este medidor que aún no se ejecutan. Proyecta cuándo el uso
     * alcanzará su límite (uso de referencia + intervalo) y, si cae dentro del horizonte, abre o actualiza el aviso del
     * medidor con ese límite. @return list<array<string, mixed>> resultados por plan
     */
    public function evaluarUso(Medidor $medidor): array
    {
        $planes = Mantenimiento::query()->where('medidor_id', $medidor->id)
            ->whereIn('disparador', [DisparadorMantenimiento::Uso->value, DisparadorMantenimiento::TiempoOUso->value])
            ->whereIn('estado', [EstadoMantenimiento::Programado->value, EstadoMantenimiento::Aprobado->value])
            ->whereNotNull('intervalo_uso')->orderBy('fecha_programada')->get();
        $resultados = [];
        foreach ($planes as $plan) {
            $limite = (float) $plan->uso_referencia + (float) $plan->intervalo_uso;
            $resultado = $this->prediccion->evaluar($medidor, 180, $limite) + ['mantenimiento_id' => $plan->id, 'limite' => $limite];
            $resultados[] = $resultado;
            if (($resultado['estado'] ?? null) === 'riesgo') {
                $this->guardarAviso($medidor, ['umbral' => 'uso'] + $resultado,
                    'Plan '.$plan->codigo.' «'.$plan->nombre.'»: cada '.(float) $plan->intervalo_uso.' desde '.(float) $plan->uso_referencia.'.');
                break; // un aviso abierto por medidor: el del plan que vence primero
            }
        }

        return $resultados;
    }

    /** Evalúa todos los medidores activos con umbral o con planes por uso. @return int avisos abiertos tras la evaluación */
    public function evaluarTodos(): int
    {
        Medidor::query()->where('activo', true)->whereNull('retirado_at')
            ->where(fn ($q) => $q->whereNotNull('umbral_maximo')->orWhereNotNull('umbral_minimo'))
            ->orderBy('id')->each(fn (Medidor $m) => $this->evaluar($m));
        Medidor::query()->where('activo', true)->whereNull('retirado_at')
            ->whereIn('id', Mantenimiento::query()->whereNotNull('medidor_id')->select('medidor_id'))
            ->orderBy('id')->each(fn (Medidor $m) => $this->evaluarUso($m));

        return AvisoRiesgo::query()->where('estado', AvisoRiesgo::ABIERTO)->count();
    }

    /**
     * «Evaluar ahora» desde la pantalla: los medidores con umbral de las infraestructuras que la cuenta gestiona (el
     * Administrador, todas). Devuelve cuántos medidores se evaluaron. La evaluación diaria programada usa evaluarTodos().
     */
    public function evaluarAlcance(User $actor): int
    {
        $todas = $actor->puedeAcceder() && $actor->rolDefinido() === Rol::Administrador;
        $propias = app(AlcanceInfraestructura::class)->gestionadas($actor);
        if (! $todas && $propias === []) {
            throw new AuthorizationException('Solo el Supervisor de la infraestructura o el Administrador evalúan el riesgo.');
        }
        $evaluados = 0;
        Medidor::query()->where('activo', true)->whereNull('retirado_at')
            ->where(fn ($q) => $q->whereNotNull('umbral_maximo')->orWhereNotNull('umbral_minimo'))
            ->when(! $todas, fn ($q) => $q->whereHas('activoMedido', fn ($a) => $a->whereIn('infraestructura_id', $propias)))
            ->orderBy('id')->each(function (Medidor $m) use (&$evaluados) {
                $this->evaluar($m);
                $evaluados++;
            });

        return $evaluados;
    }

    /** El Supervisor del activo programa un mantenimiento predictivo a partir del aviso. */
    public function programar(User $actor, AvisoRiesgo $aviso, string $fecha, ?int $responsableId): Mantenimiento
    {
        return DB::transaction(function () use ($actor, $aviso, $fecha, $responsableId) {
            $actual = $this->bloquear($actor, $aviso);
            $mantenimiento = $this->mantenimientos->crear($actor, ['activo_id' => $actual->activo_id, 'tipo' => 'predictivo',
                'nombre' => mb_substr('Predictivo · '.$actual->medidor->nombre.' (umbral '.$actual->umbral.')', 0, 150),
                'descripcion' => 'Aviso '.$actual->codigo.': se estima alcanzar el umbral el '.$actual->fecha_estimada->format('d/m/Y').' (confianza '.$actual->confianza.').',
                'fecha_programada' => $fecha, 'responsable_id' => $responsableId]);
            $actual->forceFill(['estado' => AvisoRiesgo::PROGRAMADO, 'mantenimiento_id' => $mantenimiento->id, 'decidido_por_id' => $actor->id, 'decidido_at' => now()])->save();

            return $mantenimiento;
        });
    }

    public function descartar(User $actor, AvisoRiesgo $aviso, string $motivo): AvisoRiesgo
    {
        return DB::transaction(function () use ($actor, $aviso, $motivo) {
            $actual = $this->bloquear($actor, $aviso);
            $actual->forceFill(['estado' => AvisoRiesgo::DESCARTADO, 'motivo' => $motivo, 'decidido_por_id' => $actor->id, 'decidido_at' => now()])->save();

            return $actual;
        });
    }

    private function bloquear(User $actor, AvisoRiesgo $aviso): AvisoRiesgo
    {
        $actual = AvisoRiesgo::query()->with(['activo', 'medidor'])->lockForUpdate()->findOrFail($aviso->id);
        if ($actual->estado !== AvisoRiesgo::ABIERTO) {
            throw ValidationException::withMessages(['aviso' => 'Este aviso ya fue decidido.']);
        }
        Gate::forUser($actor)->authorize('gestionaActivo', [Mantenimiento::class, $actual->activo]);

        return $actual;
    }
}
