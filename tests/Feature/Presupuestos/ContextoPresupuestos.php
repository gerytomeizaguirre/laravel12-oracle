<?php

namespace Tests\Feature\Presupuestos;

use App\Actions\Presupuestos\GestionarDesignacionEconomica;
use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Models\Actividad;
use App\Models\CategoriaPresupuestaria;
use App\Models\Moneda;
use App\Models\PartidaPresupuesto;
use App\Models\Presupuesto;
use App\Models\Proceso;
use App\Models\User;
use App\Models\VersionPresupuesto;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Actividades\ContextoActividades;
use Tests\Feature\Activos\ContextoActivos;
use Tests\Feature\Operaciones\ConAutorizacionTecnica;

/**
 * M10.1: orden planificada del área de Mantenimiento con proceso asignado. Laura (supervisora de la orden) prepara
 * el presupuesto; Sofía (supervisora del área, aprobadora designada y ajena a la orden) lo decide. Moneda y
 * categorías las registra el Administrador: ninguna se presupone.
 */
trait ContextoPresupuestos
{
    use ConAutorizacionTecnica, ContextoActividades, ContextoActivos;

    protected Proceso $procesoOrden;

    protected User $sofia;

    protected Actividad $tarea;

    protected Moneda $moneda;

    protected CategoriaPresupuestaria $materiales;

    protected CategoriaPresupuestaria $manoObra;

    protected function prepararPresupuestos(EstadoOperacion $estado = EstadoOperacion::Planificada): void
    {
        $this->prepararContexto($estado);
        $this->procesoOrden = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Servicios eléctricos', 'area_id' => $this->area->id]);
        $this->sofia = User::factory()->rol('supervisor')->create(['name' => 'Sofía Herrera']);
        $this->area->supervisores()->attach($this->sofia->id);
        foreach ([$this->laura, $this->pedro, $this->sofia] as $usuario) {
            $this->procesoOrden->usuarios()->attach($usuario, ['activo' => true]);
        }
        $this->operacion->forceFill(['proceso_id' => $this->procesoOrden->id])->save();
        $this->tarea = $this->actividad(EstadoActividad::Pendiente, ['fecha_inicio' => '2026-12-05', 'fecha_limite' => '2026-12-10']);
        $this->actingAs($this->admin)->post(route('areas.aprobadores.store', $this->area), ['user_id' => $this->sofia->id])->assertSessionHasNoErrors();

        $this->catalogo('moneda', 'XTS', 'Moneda de prueba');
        $this->catalogo('categoria', 'MAT', 'Materiales');
        $this->catalogo('categoria', 'MO', 'Mano de obra');
        $this->moneda = Moneda::query()->where('codigo', 'XTS')->sole();
        $this->materiales = CategoriaPresupuestaria::query()->where('codigo', 'MAT')->sole();
        $this->manoObra = CategoriaPresupuestaria::query()->where('codigo', 'MO')->sole();
        foreach ($this->designacionesDelEscenario() ? [[$this->laura, 'gestor'], [$this->sofia, 'gestor'], [$this->sofia, 'aprobador'], [$this->sofia, 'conciliador']] : [] as [$usuario, $facultad]) {
            app(GestionarDesignacionEconomica::class)->designar($this->admin, [
                'user_id' => $usuario->id, 'facultad' => $facultad, 'area_id' => $this->area->id,
                'proceso_id' => $this->procesoOrden->id, 'excepcional' => false,
                'vigente_desde' => now()->format('Y-m-d H:i:s'),
                'motivo' => 'Designación explícita del escenario de regresión.',
            ]);
        }
        // B-01 (D-02): el Auditor consulta la orden por su asignación explícita al proceso, no de forma global.
        $this->procesoOrden->usuarios()->attach($this->auditor, ['activo' => true]);
        $this->flushSession();
    }

    protected function designacionesDelEscenario(): bool
    {
        return true;
    }

    protected function catalogo(string $tipo, string $codigo, string $nombre): TestResponse
    {
        return $this->actingAs($this->admin)->post(route('catalogos-presupuestarios.store'), compact('tipo', 'codigo', 'nombre'))->assertSessionHasNoErrors();
    }

    protected function crear(?User $actor = null, array $datos = []): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->from(route('operaciones.presupuesto.show', $this->operacion))
            ->post(route('operaciones.presupuesto.store', $this->operacion), $datos + ['moneda_id' => $this->moneda->id, 'token_envio' => (string) Str::uuid()]);
    }

    protected function partida(array $datos = [], ?User $actor = null, ?int $versionId = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->from(route('operaciones.presupuesto.show', $this->operacion))
            ->post(route('operaciones.presupuesto.partidas.store', [$this->operacion, $versionId ?? $this->vigente()->id]), $datos + [
                'categoria_presupuestaria_id' => $this->materiales->id, 'concepto' => 'Cable THHN', 'cantidad' => '1', 'precio_unitario' => '100',
            ]);
    }

    protected function presentar(?User $actor = null, ?int $versionId = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->from(route('operaciones.presupuesto.show', $this->operacion))
            ->post(route('operaciones.presupuesto.versiones.presentar', [$this->operacion, $versionId ?? $this->vigente()->id]));
    }

    protected function decidir(User $actor, string $decision, ?string $motivo = null): TestResponse
    {
        return $this->actingAs($actor)->from(route('operaciones.presupuesto.show', $this->operacion))
            ->patch(route('operaciones.autorizaciones.decidir', [$this->operacion, $this->vigente()->solicitud_autorizacion_id]), array_filter(['decision' => $decision, 'motivo' => $motivo]));
    }

    protected function nuevaVersion(?User $actor = null, ?string $token = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->from(route('operaciones.presupuesto.show', $this->operacion))
            ->post(route('operaciones.presupuesto.versiones.store', $this->operacion), ['token_envio' => $token ?? (string) Str::uuid()]);
    }

    protected function presupuesto(): Presupuesto
    {
        return Presupuesto::query()->where('operacion_id', $this->operacion->id)->sole();
    }

    protected function vigente(): VersionPresupuesto
    {
        return $this->presupuesto()->versiones()->orderByDesc('numero')->firstOrFail();
    }

    /** Presupuesto con partidas 500 + 300 = 800 presentado por Laura. */
    protected function presentado(array $importes = ['500', '300']): VersionPresupuesto
    {
        $this->crear()->assertSessionHasNoErrors();
        foreach ($importes as $i => $importe) {
            $this->partida(['concepto' => 'Partida '.($i + 1), 'precio_unitario' => $importe])->assertSessionHasNoErrors();
        }
        $this->presentar()->assertSessionHasNoErrors();
        $this->flushSession();

        return $this->vigente();
    }

    protected function aprobado(array $importes = ['500', '300']): VersionPresupuesto
    {
        $this->presentado($importes);
        $this->decidir($this->sofia, 'aprobada')->assertSessionHasNoErrors();
        $this->flushSession();

        return $this->vigente();
    }

    protected function pasarA(string $estado, ?User $actor = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->from(route('operaciones.show', $this->operacion))
            ->patch(route('operaciones.estado', $this->operacion), ['estado' => $estado]);
    }

    /** @return list<string> */
    protected function importes(VersionPresupuesto $version): array
    {
        return PartidaPresupuesto::query()->where('version_presupuesto_id', $version->id)->orderBy('orden')->get()
            ->map(fn ($p) => number_format((float) $p->importe, 2, '.', ''))->all();
    }
}
