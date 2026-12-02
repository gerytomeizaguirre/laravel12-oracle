<?php

namespace Tests\Feature\Seguridad;

use App\Actions\Recursos\ActualizarRecurso;
use App\Actions\Recursos\CrearRecurso;
use App\Models\Recurso;
use App\Models\Reserva;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Recursos\ContextoRecursos;
use Tests\TestCase;

/**
 * Ronda 1, bloque B (B-30/B-17, decisión 5; D-12 §3.4): en M9 el Administrador solo asigna o cambia el área custodia
 * (con el proceso, la subárea y el activo que la acompañan). No registra recursos, no mantiene sus datos físicos, no
 * cambia la disponibilidad, no reserva ni inactiva. El acto de custodia se audita con antes/después, respeta las
 * reservas vigentes y la versión leída. No se implementa el circuito de préstamos.
 */
class CustodiaRecursosB30Test extends TestCase
{
    use ContextoRecursos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->prepararRecursos();
    }

    private function datos(Recurso $recurso, array $cambios = []): array
    {
        $recurso = $recurso->fresh();

        return $cambios + ['version' => $recurso->version, 'nombre' => $recurso->nombre, 'categoria' => $recurso->categoria->value,
            'tipo' => $recurso->tipo->value, 'estado' => $recurso->estado->value, 'area_id' => $recurso->area_id,
            'proceso_id' => $recurso->proceso_id, 'subarea_id' => $recurso->subarea_id, 'activo_id' => $recurso->activo_id,
            'cantidad_total' => $recurso->cantidad_total, 'unidad' => $recurso->unidad, 'marca_modelo' => $recurso->marca_modelo,
            'numero_serie' => $recurso->numero_serie, 'ubicacion' => $recurso->ubicacion, 'descripcion' => $recurso->descripcion,
            'observaciones' => $recurso->observaciones];
    }

    public function test_el_administrador_cambia_el_area_custodia_con_auditoria_y_sin_tocar_datos_fisicos(): void
    {
        $this->taladro->forceFill(['ubicacion' => 'Bodega central', 'observaciones' => 'Revisado'])->save();
        $antes = $this->taladro->fresh();
        $this->actingAs($this->admin)->get(route('recursos.edit', $this->taladro))->assertOk()->assertSee('data-solo-custodia', false);
        $this->actingAs($this->admin)->put(route('recursos.update', $this->taladro), $this->datos($this->taladro, ['area_id' => $this->otraArea->id]))
            ->assertSessionHasNoErrors()->assertRedirect(route('recursos.show', $this->taladro));

        $despues = $this->taladro->fresh();
        $this->assertSame([$this->otraArea->id, $antes->version + 1], [(int) $despues->area_id, (int) $despues->version]);
        foreach (['nombre', 'categoria', 'tipo', 'estado', 'cantidad_total', 'unidad', 'ubicacion', 'observaciones', 'descripcion'] as $campo) {
            $this->assertEquals($antes->{$campo}, $despues->{$campo}, $campo);
        }
        $evento = DB::table('eventos_auditoria')->where('accion', 'recurso.actualizado')->where('entidad_id', $this->taladro->id)->sole();
        $this->assertSame($this->admin->id, (int) $evento->actor_id);
        $valores = json_decode((string) $evento->valores, true);
        $this->assertEquals(['antes' => $this->area->id, 'despues' => $this->otraArea->id], $valores['area_id']);
        $this->assertArrayNotHasKey('nombre', $valores);

        // Reenviar el mismo formulario no crea otra versión ni otro evento (idempotencia).
        $this->actingAs($this->admin)->put(route('recursos.update', $this->taladro), $this->datos($antes, ['area_id' => $this->otraArea->id, 'version' => $antes->version]))
            ->assertSessionHasNoErrors();
        $this->assertSame($antes->version + 1, (int) $this->taladro->fresh()->version);
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'recurso.actualizado')->where('entidad_id', $this->taladro->id)->count());
    }

    public function test_el_acto_de_custodia_rechaza_cualquier_dato_fisico_o_disponibilidad_aunque_acompane_al_area(): void
    {
        $version = (int) $this->taladro->fresh()->version;
        foreach ([['nombre' => 'Taladro renombrado'], ['ubicacion' => 'Patio'], ['observaciones' => 'Nota'], ['categoria' => 'herramientas'],
            ['estado' => 'mantenimiento'], ['descripcion' => 'Otra']] as $cambio) {
            $campo = array_key_first($cambio);
            $this->actingAs($this->admin)->put(route('recursos.update', $this->taladro), $this->datos($this->taladro, $cambio + ['area_id' => $this->otraArea->id]))
                ->assertSessionHasErrors($campo);
            $this->assertThrows(fn () => app(ActualizarRecurso::class)->ejecutar($this->admin, $this->taladro->fresh(),
                $this->datos($this->taladro, $cambio + ['area_id' => $this->otraArea->id])), ValidationException::class);
        }
        $fresco = $this->taladro->fresh();
        $this->assertSame([$this->area->id, $version, 'Taladro percutor', 'disponible'],
            [(int) $fresco->area_id, (int) $fresco->version, $fresco->nombre, $fresco->estado->value]);
        $this->assertSame(0, DB::table('eventos_auditoria')->where('accion', 'recurso.actualizado')->count());
    }

    public function test_custodia_respeta_reservas_vigentes_version_e_ids_inexistentes(): void
    {
        // Con reservas vigentes no cambia el área (regla existente de M9, también para el acto administrativo).
        $this->reserva($this->taladro, '2026-12-03 08:00', '2026-12-03 12:00');
        $this->actingAs($this->admin)->put(route('recursos.update', $this->taladro), $this->datos($this->taladro, ['area_id' => $this->otraArea->id]))
            ->assertSessionHasErrors('area_id');
        $this->assertSame($this->area->id, (int) $this->taladro->fresh()->area_id);
        $this->assertSame(1, Reserva::query()->count());

        // Formulario obsoleto: rechazado.
        $leido = $this->datos($this->andamios);
        $this->actingAs($this->laura)->put(route('recursos.update', $this->andamios), ['nombre' => 'Andamio renovado'] + $leido)->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->put(route('recursos.update', $this->andamios), ['area_id' => $this->otraArea->id] + $leido)->assertSessionHasErrors('version');
        $this->assertSame($this->area->id, (int) $this->andamios->fresh()->area_id);

        // Área inexistente o manipulada: rechazada sin cambios.
        $this->actingAs($this->admin)->put(route('recursos.update', $this->andamios), $this->datos($this->andamios, ['area_id' => 999999]))
            ->assertSessionHasErrors('area_id');
        $this->assertSame($this->area->id, (int) $this->andamios->fresh()->area_id);
    }

    public function test_alta_reservas_e_inactivacion_siguen_vedadas_y_los_demas_roles_no_ganan_custodia(): void
    {
        $this->assertThrows(fn () => app(CrearRecurso::class)->ejecutar($this->admin, ['codigo' => 'ADM-01', 'nombre' => 'Generador',
            'categoria' => 'equipos', 'tipo' => 'individual', 'estado' => 'disponible', 'area_id' => $this->area->id,
            'token_envio' => (string) Str::uuid()]), AuthorizationException::class);
        $this->assertFalse(Recurso::query()->where('codigo', 'ADM-01')->exists());
        $this->actingAs($this->admin)->post(route('recursos.reservas.store', $this->taladro), $this->datosReserva())->assertForbidden();
        $this->actingAs($this->admin)->patch(route('recursos.inactivar', $this->taladro), ['version' => 1, 'motivo' => 'Baja administrativa'])->assertForbidden();
        $this->actingAs($this->admin)->get(route('recursos.show', $this->taladro))->assertOk()->assertSee('Asignar área custodia')->assertDontSee('Nueva reserva');

        foreach ([$this->pedro, $this->auditor, $this->otroSupervisor] as $actor) {
            $this->assertFalse(Gate::forUser($actor)->allows('asignarCustodia', $this->taladro), $actor->rol);
            $this->actingAs($actor)->put(route('recursos.update', $this->taladro), $this->datos($this->taladro, ['area_id' => $this->otraArea->id]))
                ->assertForbidden();
        }
        // Un Administrador desactivado pierde también la custodia.
        $this->admin->forceFill(['activo' => false])->save();
        $this->assertFalse(Gate::forUser($this->admin->fresh())->allows('update', $this->taladro));
        $this->assertSame($this->area->id, (int) $this->taladro->fresh()->area_id);
        // Un recurso inactivo (baja registrada por su custodio) no admite el acto de custodia.
        $this->admin->forceFill(['activo' => true])->save();
        $this->actingAs($this->otroSupervisor)->patch(route('recursos.inactivar', $this->ajeno), ['version' => 1, 'motivo' => 'Baja por obsolescencia del equipo'])
            ->assertSessionHasNoErrors();
        $this->assertTrue($this->ajeno->fresh()->inactivo());
        $this->assertFalse(Gate::forUser($this->admin->fresh())->allows('asignarCustodia', $this->ajeno->fresh()));
    }
}
