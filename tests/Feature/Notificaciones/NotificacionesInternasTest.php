<?php

namespace Tests\Feature\Notificaciones;

use App\Models\Activo;
use App\Models\Area;
use App\Models\Mantenimiento;
use App\Models\User;
use App\Notifications\AvisoInterno;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/**
 * Centro de notificaciones: solo avisos propios, lectura idempotente, selección que ignora ajenas, apertura que
 * reautoriza la entidad, estados vacíos y acceso anónimo o de cuentas inactivas.
 */
class NotificacionesInternasTest extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    private User $supervisor;

    private User $pedro;

    private User $lucia;

    private Activo $equipo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::create(2026, 11, 27, 10, 0, 0, Zona::ZONA));
        $area = Area::factory()->create();
        $proceso = $this->proceso(['area_id' => $area->id]);
        $this->supervisor = $this->lectorCon('supervisor', $proceso);
        $this->supervisor->forceFill(['area_id' => $area->id])->save();
        $area->supervisores()->attach($this->supervisor->id);
        $this->pedro = $this->lectorCon('operador', $proceso);
        $this->pedro->forceFill(['name' => 'Pedro Operador', 'area_id' => $area->id])->save();
        $this->lucia = $this->lectorCon('operador', $proceso);
        $this->lucia->forceFill(['name' => 'Lucía Paz', 'area_id' => $area->id])->save();
        // El activo se crea al final: queda en la infraestructura del área, con su Supervisor y sus operadores.
        $this->equipo = $this->activo($proceso, $this->tipo([$proceso]));
    }

    private function avisar(User $usuario, string $titulo, ?Mantenimiento $mantenimiento = null): DatabaseNotification
    {
        $usuario->notify(new AvisoInterno('tarea.hoy', 'prueba:'.$titulo.':'.$usuario->id, $titulo, 'Detalle de '.$titulo,
            'mantenimiento', $mantenimiento?->id ?? 0));

        return DatabaseNotification::query()->where('notifiable_id', $usuario->id)->latest('created_at')->latest('id')->firstOrFail();
    }

    private function avisos(User $usuario): Collection
    {
        return DatabaseNotification::query()->where('notifiable_id', $usuario->id)->get();
    }

    private function mantenimiento(User $responsable): Mantenimiento
    {
        $this->actingAs($this->supervisor)->post(route('mantenimientos.store'), ['activo_id' => $this->equipo->id, 'tipo' => 'preventivo',
            'nombre' => 'Preventivo del equipo', 'periodicidad' => 'mensual', 'fecha_programada' => '2026-11-27', 'responsable_id' => $responsable->id])
            ->assertSessionHasNoErrors();

        return Mantenimiento::query()->latest('id')->firstOrFail();
    }

    public function test_centro_lista_solo_propias_y_marcado_idempotente(): void
    {
        $propia = $this->avisar($this->pedro, 'Aviso para Pedro');
        $ajena = $this->avisar($this->lucia, 'Aviso para Lucía');

        $this->actingAs($this->pedro)->get(route('notificaciones.index'))->assertOk()
            ->assertSee('Aviso para Pedro')->assertDontSee('Aviso para Lucía')
            ->assertSee('Notificaciones: 1 sin leer')->assertSee('name="_token"', false);
        $this->assertNull($propia->fresh()->read_at, 'Consultar no marca como leída.');

        $this->actingAs($this->pedro)->patch(route('notificaciones.leer', $ajena->id))->assertNotFound();
        $this->actingAs($this->pedro)->post(route('notificaciones.abrir', $ajena->id))->assertNotFound();
        $this->actingAs($this->pedro)->patch(route('notificaciones.leer', 'no-es-uuid'))->assertNotFound();
        $this->assertNull($ajena->fresh()->read_at);

        $this->actingAs($this->pedro)->patch(route('notificaciones.leer', $propia->id))->assertRedirect();
        $leida = $propia->fresh()->read_at;
        $this->travel(5)->minutes();
        $this->actingAs($this->pedro)->patch(route('notificaciones.leer', $propia->id))->assertRedirect();
        $this->assertEquals($leida, $propia->fresh()->read_at, 'Repetir no cambia la fecha de lectura.');
        $this->actingAs($this->pedro)->get(route('notificaciones.index'))->assertSee('Notificaciones: ninguna sin leer');
    }

    public function test_marcar_seleccionadas_ignora_ajenas(): void
    {
        $this->avisar($this->pedro, 'Primero');
        $this->avisar($this->pedro, 'Segundo');
        $ajena = $this->avisar($this->lucia, 'Ajeno')->id;
        $propias = $this->avisos($this->pedro)->pluck('id')->all();

        $this->actingAs($this->pedro)->patch(route('notificaciones.leer-seleccionadas'), ['ids' => [...$propias, $ajena]])
            ->assertSessionHas('status', 'Se marcaron 2 notificaciones como leídas.');
        $this->assertSame(0, $this->pedro->unreadNotifications()->count());
        $this->assertNull(DatabaseNotification::query()->find($ajena)->read_at);
        $this->actingAs($this->pedro)->patch(route('notificaciones.leer-seleccionadas'), ['ids' => []])->assertSessionHasErrors('ids');
        $this->actingAs($this->pedro)->patch(route('notificaciones.leer-seleccionadas'), ['ids' => ['1 OR 1=1']])->assertSessionHasErrors('ids.0');
    }

    public function test_abrir_reautoriza_la_entidad(): void
    {
        $mantenimiento = $this->mantenimiento($this->pedro);
        $aviso = $this->avisar($this->supervisor, 'Mantenimiento del equipo', $mantenimiento);
        $this->actingAs($this->supervisor)->post(route('notificaciones.abrir', $aviso->id))->assertRedirect(route('mantenimientos.show', $mantenimiento));
        $this->assertNotNull($aviso->fresh()->read_at);

        // Un aviso que apunta a una entidad que la cuenta ya no puede consultar no la abre.
        $ajeno = User::factory()->rol('supervisor')->create();
        $otro = $this->avisar($ajeno, 'Aviso trasladado', $mantenimiento);
        $this->assertFalse($ajeno->can('view', $mantenimiento));
        $this->actingAs($ajeno)->post(route('notificaciones.abrir', $otro->id))
            ->assertRedirect(route('notificaciones.index'))->assertSessionHas('status', 'El elemento de esta notificación ya no está disponible para tu cuenta.');
        // Un tipo de entidad retirado (orden de trabajo) tampoco abre nada.
        $retirado = $this->avisar($this->pedro, 'Orden anterior');
        DB::table('notifications')->where('id', $retirado->id)->update(['data' => json_encode($retirado->data + ['entidad_tipo' => 'operacion', 'entidad_id' => 1])]);
        $this->actingAs($this->pedro)->post(route('notificaciones.abrir', $retirado->id))->assertRedirect(route('notificaciones.index'));
    }

    public function test_estados_vacios_distinguen_sin_avisos_sin_pendientes_y_filtros(): void
    {
        $this->actingAs($this->pedro)->get(route('notificaciones.index'))->assertOk()->assertSee('No tienes notificaciones.')
            ->assertDontSee('Recordatorios de fechas');
        $this->avisar($this->pedro, 'Aviso leído');
        $this->pedro->unreadNotifications()->update(['read_at' => now()]);
        $this->actingAs($this->pedro)->get(route('notificaciones.index', ['estado' => 'no_leidas']))->assertOk()->assertSee('No tienes notificaciones sin leer.');
        $this->actingAs($this->pedro)->get(route('notificaciones.index', ['tipo' => 'ticket.asignado']))->assertOk()->assertSee('No hay notificaciones visibles con los filtros actuales.');
        $this->actingAs($this->pedro)->get(route('notificaciones.index', ['tipo' => '<b>x</b>']))->assertSessionHasErrors('tipo');
        $this->actingAs($this->pedro)->get(route('notificaciones.index'))->assertOk()->assertSee('Leída');
    }

    public function test_acceso_anonimo_e_inactivo(): void
    {
        $this->get(route('notificaciones.index'))->assertRedirect(route('login'));
        $this->patch(route('notificaciones.leer-seleccionadas'), ['ids' => []])->assertRedirect(route('login'));
        $this->pedro->forceFill(['activo' => false])->save();
        $this->actingAs($this->pedro->fresh())->get(route('notificaciones.index'))->assertRedirect(route('login'));
        $this->assertGuest();
    }
}
