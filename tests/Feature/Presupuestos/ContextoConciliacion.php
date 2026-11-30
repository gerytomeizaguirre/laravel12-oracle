<?php

namespace Tests\Feature\Presupuestos;

use App\Contracts\Operaciones\ControlIncidenciasOrden;
use App\Enums\EstadoComprobacion;
use App\Enums\EstadoRequisito;
use App\Models\CierreFinanciero;
use App\Models\Operacion;
use App\Models\User;
use App\Queries\Presupuestos\ConciliacionEconomica;
use App\Support\Operaciones\RequisitoCierre;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** M10.5: conciliación calculada, flujo técnico real hasta la recepción conforme y solicitudes de cierre por HTTP. */
trait ContextoConciliacion
{
    use ContextoPagos;

    /** @return array<string, mixed> */
    protected function conciliacion(): array
    {
        return app(ConciliacionEconomica::class)->evaluar($this->operacion->fresh());
    }

    protected function comprobacion(string $clave): EstadoComprobacion
    {
        return collect($this->conciliacion()['comprobaciones'])->firstWhere('clave', $clave)['estado'];
    }

    protected function detalle(string $clave): string
    {
        return collect($this->conciliacion()['comprobaciones'])->firstWhere('clave', $clave)['detalle'];
    }

    protected function evaluarHttp(?User $actor = null, ?string $token = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->from(route('operaciones.conciliacion.show', $this->operacion))
            ->post(route('operaciones.conciliacion.evaluar', $this->operacion), ['token_envio' => $token ?? (string) Str::uuid()]);
    }

    protected function solicitarHttp(?User $actor = null, ?string $huella = null, ?string $token = null, bool $confirmar = true): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->from(route('operaciones.conciliacion.show', $this->operacion))
            ->post(route('operaciones.conciliacion.solicitar', $this->operacion), array_filter([
                'token_envio' => $token ?? (string) Str::uuid(), 'huella' => $huella ?? $this->conciliacion()['huella'], 'confirmacion' => $confirmar ? '1' : null,
            ]));
    }

    protected function retirarHttp(CierreFinanciero $cierre, ?User $actor = null, ?string $token = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->from(route('operaciones.conciliacion.show', $this->operacion))
            ->post(route('operaciones.conciliacion.retirar', [$this->operacion, $cierre->id]), ['token_envio' => $token ?? (string) Str::uuid()]);
    }

    /** M7 acreditado por una implementación de prueba (la orden general no tiene relación de tickets modelada). */
    protected function incidenciasResueltas(): void
    {
        $this->app->bind(ControlIncidenciasOrden::class, fn () => new class implements ControlIncidenciasOrden
        {
            public function requisito(Operacion $operacion): RequisitoCierre
            {
                return new RequisitoCierre('incidencias', 'Incidencias resueltas (M7)', EstadoRequisito::Cumplido, 'Sin incidencias abiertas.');
            }
        });
    }

    /** Flujo real M5.3/M5.4: autorización técnica, ejecución por Pedro, recepción solicitada por Laura y conforme de Sofía. */
    protected function concluirTecnicamente(): void
    {
        $this->actingAs($this->laura)->post(route('operaciones.autorizaciones.store', $this->operacion), ['tipo' => 'tecnica'])->assertSessionHasNoErrors();
        $solicitud = $this->operacion->solicitudesAutorizacion()->where('tipo', 'tecnica')->orderByDesc('numero')->firstOrFail();
        $this->actingAs($this->sofia)->patch(route('operaciones.autorizaciones.decidir', [$this->operacion, $solicitud]), ['decision' => 'aprobada'])->assertSessionHasNoErrors();
        $this->pasarA('en_ejecucion')->assertSessionHasNoErrors();
        $this->actingAs($this->pedro)->patch(route('actividades.estado', $this->tarea), ['estado' => 'en_ejecucion'])->assertSessionHasNoErrors();
        $this->actingAs($this->pedro)->patch(route('actividades.avance', $this->tarea), ['avance' => 100])->assertSessionHasNoErrors();
        $this->actingAs($this->pedro)->patch(route('actividades.estado', $this->tarea), ['estado' => 'completada'])->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $this->operacion), [])->assertSessionHasNoErrors();
        $recepcion = $this->operacion->recepciones()->orderByDesc('numero')->firstOrFail();
        $this->actingAs($this->sofia)->patch(route('operaciones.recepciones.decidir', [$this->operacion, $recepcion]), ['decision' => 'conforme', 'declara_sin_incidencias' => '1'])->assertSessionHasNoErrors();
        $this->flushSession();
    }

    /** Autorizado 10,000; compromiso 8,000 completamente gastado y pagado, con evidencias; orden concluida técnicamente. */
    protected function ordenConciliable(): void
    {
        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('8000', $this->compromisoActivo('8000')->id);
        $this->pagoRegistrado($gasto, '8000');
        $this->incidenciasResueltas();
        $this->concluirTecnicamente();
    }
}
