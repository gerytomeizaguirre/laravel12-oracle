<?php

namespace Tests\Feature\Proyectos;

use App\Models\AsignacionPresupuestoInfraestructura;
use App\Models\InfraestructuraCritica;
use App\Models\Moneda;
use App\Models\PresupuestoAnual;
use App\Models\Proveedor;
use App\Models\ProyectoInfraestructura;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Queries\Finanzas\EstadoCuentaInfraestructura;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Organizacion\ContextoInfraestructura;
use Tests\TestCase;

/**
 * Versión reducida, etapa 7: un proyecto que crea una infraestructura nueva (Administrador, presupuesto institucional,
 * híbrido con contratista) y otro dentro de una existente (su Supervisor, presupuesto de la infraestructura).
 */
class ProyectosInfraestructuraTest extends TestCase
{
    use ContextoInfraestructura, RefreshDatabase;

    private User $admin;

    private User $supervisor;

    private User $designado;

    private User $operador;

    private InfraestructuraCritica $dc;

    private PresupuestoAnual $presupuesto;

    private Proveedor $contratista;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::create(2026, 3, 2, 9, 0, 0, Zona::ZONA));
        $this->admin = User::factory()->administrador()->create();
        $this->supervisor = $this->crearSupervisor();
        $this->designado = $this->crearSupervisor();
        $this->dc = $this->crearInfraestructura($this->supervisor, ['codigo' => 'DC-1', 'nombre' => 'Centro de datos']);
        $this->operador = $this->crearOperador($this->dc);
        $moneda = (new Moneda)->forceFill(['codigo' => 'HNL', 'nombre' => 'Lempira', 'activo' => true, 'creado_por_id' => $this->admin->id]);
        $moneda->save();
        $this->presupuesto = (new PresupuestoAnual)->forceFill(['anio' => 2026, 'moneda_id' => $moneda->id, 'monto_total' => '1000000.00', 'creado_por_id' => $this->admin->id]);
        $this->presupuesto->save();
        $this->contratista = (new Proveedor)->forceFill(['codigo' => 'CTR-1', 'clase' => Proveedor::CONTRATISTA, 'token_envio' => (string) Str::uuid(), 'razon_social' => 'Constructora Norte S. A.',
            'razon_clave' => 'constructora norte', 'contacto_comercial' => 'Ana', 'correo' => 'ventas@example.test', 'telefono' => '555', 'activo' => true, 'creado_por_id' => $this->admin->id]);
        $this->contratista->save();
    }

    private function estado(User $actor, ProyectoInfraestructura $p, string $accion, array $extra = [])
    {
        return $this->actingAs($actor)->patch(route('proyectos-infraestructura.estado', $p), ['accion' => $accion] + $extra);
    }

    private function completarTareas(ProyectoInfraestructura $p, User $actor): void
    {
        foreach ($p->tareas()->get() as $t) {
            $usuario = $t->responsable_id === $actor->id ? $actor : User::query()->findOrFail($t->responsable_id);
            $this->actingAs($usuario)->patch(route('tareas-trabajo.avance', $t), ['estado' => 'completada', 'comentario' => 'Hecho'])->assertSessionHasNoErrors();
        }
    }

    public function test_proyecto_hibrido_que_crea_una_infraestructura_nueva(): void
    {
        $datos = ['alcance' => 'nueva', 'modalidad' => 'hibrida', 'nombre' => 'Nueva subestación sur', 'supervisor_id' => $this->designado->id,
            'nueva_codigo' => 'SUB-S', 'nueva_nombre' => 'Subestación sur', 'nueva_criticidad' => 'alta'];
        // Solo el Administrador la crea; designa a un Supervisor (no a un operador).
        $this->actingAs($this->supervisor)->post(route('proyectos-infraestructura.store'), $datos)->assertSessionHasErrors('alcance');
        $this->actingAs($this->admin)->post(route('proyectos-infraestructura.store'), ['supervisor_id' => $this->operador->id] + $datos)->assertSessionHasErrors('supervisor_id');
        $this->actingAs($this->admin)->post(route('proyectos-infraestructura.store'), $datos)->assertRedirect();
        $p = ProyectoInfraestructura::query()->sole();
        $this->assertSame(['creado', $this->designado->id], [$p->estado->value, (int) $p->supervisor_id]);

        // El Administrador asigna el presupuesto institucional y lo ve; el Supervisor designado no lo asigna.
        $this->actingAs($this->designado)->post(route('proyectos-infraestructura.presupuesto', $p), ['presupuesto_anual_id' => $this->presupuesto->id, 'monto' => '300000'])
            ->assertSessionHasErrors('monto');
        $this->actingAs($this->admin)->post(route('proyectos-infraestructura.presupuesto', $p), ['presupuesto_anual_id' => $this->presupuesto->id, 'monto' => '300000'])
            ->assertSessionHasNoErrors();
        $this->assertSame(70000000, app(EstadoCuentaInfraestructura::class)->sinDistribuir($this->presupuesto));
        $this->actingAs($this->admin)->get(route('proyectos-infraestructura.show', $p))->assertOk()->assertSee('data-presupuesto-proyecto', false);

        // Planificación: tareas de personal propio y de contratista (híbrido). Sin contrato no inicia.
        $this->estado($this->admin, $p, 'planificar')->assertSessionHasErrors('estado');
        $this->estado($this->designado, $p, 'planificar')->assertSessionHasNoErrors();
        $tarea = fn (array $d) => $this->actingAs($this->designado)->post(route('proyectos-infraestructura.tareas.store', $p), $d + ['fecha_prevista' => '2026-03-10']);
        // La tarea de contratista exige que el contratista esté en el proyecto; se agrega sin contrato y no inicia.
        $tarea(['descripcion' => 'Obra civil', 'ejecutor' => 'contratista', 'contratista_id' => $this->contratista->id])->assertSessionHasErrors('contratista_id');
        $contratista = fn (array $d) => $this->actingAs($this->designado)->post(route('proyectos-infraestructura.contratistas.store', $p), $d + ['contratista_id' => $this->contratista->id]);
        $contratista([])->assertSessionHasNoErrors();
        $tarea(['descripcion' => 'Obra civil', 'ejecutor' => 'contratista', 'contratista_id' => $this->contratista->id])->assertSessionHasNoErrors();
        $tarea(['descripcion' => 'Pruebas de energía', 'ejecutor' => 'propio', 'responsable_id' => $this->operador->id])->assertSessionHasNoErrors();
        $this->assertSame(['contratista', 'propio'], TareaTrabajo::query()->orderBy('id')->pluck('ejecutor')->all());
        $this->estado($this->designado, $p, 'iniciar')->assertSessionHasErrors('estado');
        $contratista(['contrato' => 'CT-2026-015'])->assertSessionHasNoErrors();

        // Ejecución: el operador avanza solo con el proyecto en ejecución; el avance completo lo envía a recepción.
        $operadorTarea = TareaTrabajo::query()->where('ejecutor', 'propio')->sole();
        $this->actingAs($this->operador)->patch(route('tareas-trabajo.avance', $operadorTarea), ['estado' => 'completada'])->assertForbidden();
        $this->estado($this->designado, $p, 'iniciar')->assertSessionHasNoErrors();
        $this->estado($this->designado, $p, 'recepcion')->assertSessionHasErrors('estado');
        $this->completarTareas($p, $this->designado);
        $this->estado($this->designado, $p, 'recepcion')->assertSessionHasNoErrors();

        // La recibe el Administrador: la infraestructura queda incorporada con su Supervisor y el saldo vuelve.
        $this->estado($this->designado, $p, 'recibir')->assertSessionHasErrors('estado');
        $this->estado($this->admin, $p, 'recibir')->assertSessionHasNoErrors();
        $p->refresh();
        $nueva = InfraestructuraCritica::query()->where('codigo', 'SUB-S')->sole();
        $this->assertSame(['cerrado', $nueva->id, [$this->designado->id], '300000.00'], [$p->estado->value, (int) $p->infraestructura_id,
            $nueva->supervisores()->pluck('users.id')->map(fn ($id) => (int) $id)->all(), (string) $p->saldo_devuelto]);
        $this->assertSame(100000000, app(EstadoCuentaInfraestructura::class)->sinDistribuir($this->presupuesto));
        $this->actingAs($this->admin)->get(route('proyectos-infraestructura.show', $p))->assertOk()->assertSee('data-infraestructura-incorporada', false);
    }

    public function test_proyecto_interno_dentro_de_una_infraestructura_existente(): void
    {
        (new AsignacionPresupuestoInfraestructura)->forceFill(['presupuesto_anual_id' => $this->presupuesto->id, 'infraestructura_id' => $this->dc->id,
            'monto' => '200000.00', 'asignado_por_id' => $this->admin->id])->save();
        $datos = ['alcance' => 'existente', 'modalidad' => 'interna', 'nombre' => 'Ampliación del cuarto de UPS', 'infraestructura_id' => $this->dc->id];
        // Lo crea el Supervisor de esa infraestructura (no el Administrador ni otro Supervisor).
        $this->actingAs($this->designado)->post(route('proyectos-infraestructura.store'), $datos)->assertSessionHasErrors('infraestructura_id');
        $this->actingAs($this->supervisor)->post(route('proyectos-infraestructura.store'), $datos)->assertRedirect();
        $p = ProyectoInfraestructura::query()->sole();
        $this->actingAs($this->supervisor)->post(route('proyectos-infraestructura.presupuesto', $p), ['presupuesto_anual_id' => $this->presupuesto->id, 'monto' => '250000'])
            ->assertSessionHasErrors('monto');
        $this->actingAs($this->supervisor)->post(route('proyectos-infraestructura.presupuesto', $p), ['presupuesto_anual_id' => $this->presupuesto->id, 'monto' => '80000'])
            ->assertSessionHasNoErrors();
        $this->assertSame(12000000, app(EstadoCuentaInfraestructura::class)->calcular($this->presupuesto, $this->dc->id)['disponible']);

        // Interno: no admite tareas de contratista.
        $this->estado($this->supervisor, $p, 'planificar')->assertSessionHasNoErrors();
        $this->actingAs($this->supervisor)->post(route('proyectos-infraestructura.tareas.store', $p), ['descripcion' => 'Montaje', 'ejecutor' => 'contratista',
            'contratista_id' => $this->contratista->id, 'fecha_prevista' => '2026-03-05'])->assertSessionHasErrors('ejecutor');
        $this->actingAs($this->supervisor)->post(route('proyectos-infraestructura.tareas.store', $p), ['descripcion' => 'Montaje de rack', 'ejecutor' => 'propio',
            'responsable_id' => $this->operador->id, 'fecha_prevista' => '2026-03-05'])->assertSessionHasNoErrors();
        $this->estado($this->supervisor, $p, 'iniciar')->assertSessionHasNoErrors();
        $this->actingAs($this->operador)->get(route('proyectos-infraestructura.index'))->assertOk()->assertSee($p->codigo);
        $this->completarTareas($p, $this->supervisor);
        $this->estado($this->supervisor, $p, 'recepcion')->assertSessionHasNoErrors();
        $this->estado($this->admin, $p, 'recibir')->assertSessionHasErrors('estado');
        $this->estado($this->supervisor, $p, 'recibir')->assertSessionHasNoErrors();
        $this->assertSame('cerrado', $p->fresh()->estado->value);
        // Cerrado: su presupuesto ya no queda comprometido en la infraestructura.
        $this->assertSame(20000000, app(EstadoCuentaInfraestructura::class)->calcular($this->presupuesto, $this->dc->id)['disponible']);
    }

    /** Al cerrar o cancelar, solo vuelve lo no ejecutado (presupuesto - costo real); un sobrecosto no devuelve nada. */
    public function test_saldo_devuelto_descuenta_el_costo_real(): void
    {
        $cuentas = app(EstadoCuentaInfraestructura::class);
        (new AsignacionPresupuestoInfraestructura)->forceFill(['presupuesto_anual_id' => $this->presupuesto->id, 'infraestructura_id' => $this->dc->id,
            'monto' => '200000.00', 'asignado_por_id' => $this->admin->id])->save();
        $crear = function (array $datos, User $actor, string $monto, string $costo) {
            $this->actingAs($actor)->post(route('proyectos-infraestructura.store'), $datos + ['modalidad' => 'hibrida'])->assertRedirect();
            $p = ProyectoInfraestructura::query()->latest('id')->firstOrFail();
            $this->actingAs($actor)->post(route('proyectos-infraestructura.presupuesto', $p), ['presupuesto_anual_id' => $this->presupuesto->id, 'monto' => $monto])->assertSessionHasNoErrors();
            $this->estado($p->supervisor_id === $actor->id ? $actor : User::query()->findOrFail($p->supervisor_id), $p, 'planificar')->assertSessionHasNoErrors();
            $supervisor = User::query()->findOrFail($p->supervisor_id);
            $this->actingAs($supervisor)->post(route('proyectos-infraestructura.contratistas.store', $p), ['contratista_id' => $this->contratista->id, 'contrato' => 'CT-9'])->assertSessionHasNoErrors();
            $this->actingAs($supervisor)->post(route('proyectos-infraestructura.tareas.store', $p), ['descripcion' => 'Obra civil', 'ejecutor' => 'contratista',
                'contratista_id' => $this->contratista->id, 'fecha_prevista' => '2026-03-05'])->assertSessionHasNoErrors();
            $p->tareas()->sole()->forceFill(['costo_contratacion' => $costo])->save();

            return [$p, $supervisor];
        };

        // Existente: presupuesto Q 80,000, costo Q 30,000 -> vuelven Q 50,000; la infraestructura queda con 200,000 - 30,000.
        [$p, $sup] = $crear(['alcance' => 'existente', 'nombre' => 'Ampliación del cuarto de UPS', 'infraestructura_id' => $this->dc->id], $this->supervisor, '80000', '30000.00');
        $this->assertSame(12000000, $cuentas->calcular($this->presupuesto, $this->dc->id)['disponible']);
        $this->estado($sup, $p, 'iniciar')->assertSessionHasNoErrors();
        $this->completarTareas($p, $sup);
        $this->estado($sup, $p, 'recepcion')->assertSessionHasNoErrors();
        $this->estado($sup, $p, 'recibir')->assertSessionHasNoErrors();
        $this->assertSame('50000.00', (string) $p->fresh()->saldo_devuelto);
        $this->assertSame(17000000, $cuentas->calcular($this->presupuesto, $this->dc->id)['disponible']);
        $this->actingAs($sup)->get(route('proyectos-infraestructura.show', $p))->assertOk()->assertSee('saldo devuelto');

        // Nueva y cancelada con sobrecosto: presupuesto Q 300,000, costo Q 320,000 -> no vuelve nada y el institucional pierde 300,000.
        [$n] = $crear(['alcance' => 'nueva', 'nombre' => 'Nueva subestación sur', 'supervisor_id' => $this->designado->id, 'nueva_codigo' => 'SUB-S',
            'nueva_nombre' => 'Subestación sur', 'nueva_criticidad' => 'alta'], $this->admin, '300000', '320000.00');
        $this->estado($this->admin, $n, 'cancelar', ['motivo' => 'Se suspende la obra por falta de permisos.'])->assertSessionHasNoErrors();
        $this->assertSame(['cancelado', '0.00'], [$n->fresh()->estado->value, (string) $n->fresh()->saldo_devuelto]);
        $this->assertSame(100000000 - 20000000 - 30000000, $cuentas->sinDistribuir($this->presupuesto));
    }
}
