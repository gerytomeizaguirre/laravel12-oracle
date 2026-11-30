<?php

namespace Tests\Feature\Ordenes;

use App\Actions\Operaciones\DecidirRecepcion;
use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoRecepcion;
use App\Models\RecepcionOrden;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Actividades\ContextoActividades;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/**
 * M5.4: conflicto de bloqueo al decidir una recepción (conflicto simulado de decisiones en SQLite con transacciones
 * DEFERRED). Usa DatabaseMigrations en lugar de RefreshDatabase para que la decisión sea la transacción de nivel
 * superior, como en una petición real: dentro de una transacción anidada Laravel no revierte el punto de guardado
 * ante errores de concurrencia, porque supone que el motor ya revirtió la transacción completa.
 */
class ConflictoDecisionRecepcionTest extends TestCase
{
    use ContextoActividades, ContextoActivos, DatabaseMigrations;

    private User $sofia;

    private RecepcionOrden $solicitud;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararContexto(EstadoOperacion::Planificada);
        $proceso = $this->proceso(['area_id' => $this->area->id]);
        $this->sofia = User::factory()->rol('supervisor')->create(['name' => 'Sofía Herrera']);
        $this->area->supervisores()->attach($this->sofia->id);
        foreach ([$this->laura, $this->pedro, $this->sofia] as $usuario) {
            $proceso->usuarios()->attach($usuario, ['activo' => true]);
        }
        $this->operacion->forceFill(['proceso_id' => $proceso->id])->save();
        $this->actividad(EstadoActividad::Pendiente, ['fecha_inicio' => '2026-12-05', 'fecha_limite' => '2026-12-10']);
        $this->actingAs($this->admin)->post(route('areas.aprobadores.store', $this->area), ['user_id' => $this->sofia->id])->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->post(route('operaciones.autorizaciones.store', $this->operacion), ['tipo' => 'tecnica'])->assertSessionHasNoErrors();
        $autorizacion = $this->operacion->solicitudesAutorizacion()->sole();
        $this->actingAs($this->sofia)->patch(route('operaciones.autorizaciones.decidir', [$this->operacion, $autorizacion]), ['decision' => 'aprobada'])->assertSessionHasNoErrors();
        $this->operacion->forceFill(['estado' => EstadoOperacion::EnEjecucion])->save();
        $this->operacion->actividades()->update(['estado' => EstadoActividad::Completada]);
        $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $this->operacion))->assertSessionHasNoErrors();
        $this->solicitud = $this->operacion->recepciones()->sole();
    }

    protected function tearDown(): void
    {
        // DatabaseMigrations revierte las migraciones al terminar, y la de M5.3 se niega con historial (a propósito):
        // se vacían sus tablas en la base en memoria antes de esa reversión.
        DB::table('recepciones_orden')->delete();
        DB::table('solicitudes_autorizacion')->delete();
        DB::table('aprobadores_area')->delete();
        DB::table('notifications')->delete(); // M11.2: la reversión de notifications también se niega con avisos.
        parent::tearDown();
    }

    public function test_conflicto_de_bloqueo_devuelve_un_mensaje_controlado_y_revierte_todo(): void
    {
        // Error real de SQLite cuando otra decisión simultánea tomó el bloqueo de escritura.
        DB::listen(function ($consulta) {
            if (str_starts_with($consulta->sql, 'update "recepciones_orden"')) {
                throw new QueryException('sqlite', $consulta->sql, $consulta->bindings, new \PDOException('SQLSTATE[HY000]: General error: 5 database is locked'));
            }
        });
        $this->assertSame(0, DB::transactionLevel());

        $this->actingAs($this->sofia)->from(route('operaciones.show', $this->operacion))
            ->patch(route('operaciones.recepciones.decidir', [$this->operacion, $this->solicitud]), ['decision' => 'conforme', 'declara_sin_incidencias' => '1'])
            ->assertRedirect(route('operaciones.show', $this->operacion))
            ->assertSessionHasErrors(['decision' => DecidirRecepcion::CONFLICTO]);

        // Sin decisión a medias, sin auditoría y sin transacciones abiertas.
        $fila = $this->solicitud->fresh();
        $this->assertSame([EstadoRecepcion::Pendiente, null, null], [$fila->estado, $fila->decidida_por_id, $fila->decidida_at]);
        $this->assertSame(0, DB::table('eventos_auditoria')->where('accion', 'operacion.recepcion_decidida')->count());
        $this->assertSame(0, DB::transactionLevel());
        $this->get(route('operaciones.show', $this->operacion))->assertOk()->assertSee(DecidirRecepcion::CONFLICTO);
    }
}
