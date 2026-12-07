<?php

namespace Tests\Feature\Proyectos;

use App\Models\Proveedor;
use App\Models\ProyectoInfraestructura;
use App\Models\User;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Organizacion\ContextoInfraestructura;
use Tests\TestCase;

/** Pedido del usuario: un proyecto externo o híbrido puede tener varios contratistas, cada uno con su contrato. */
class ContratistasPorProyectoTest extends TestCase
{
    use ContextoInfraestructura, RefreshDatabase;

    private function contratista(string $razon): Proveedor
    {
        $c = (new Proveedor)->forceFill(['codigo' => 'CTR-'.Str::upper(Str::random(5)), 'clase' => Proveedor::CONTRATISTA, 'token_envio' => (string) Str::uuid(),
            'razon_social' => $razon, 'razon_clave' => mb_strtolower($razon), 'contacto_comercial' => 'Contacto', 'correo' => 'c@example.test',
            'telefono' => '555', 'activo' => true, 'tipo' => 'empresa', 'creado_por_id' => User::factory()->administrador()->create()->id]);
        $c->save();

        return $c;
    }

    public function test_varios_contratistas_con_contrato_y_tareas_de_cada_uno(): void
    {
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::create(2026, 3, 2, 9, 0, 0, Zona::ZONA));
        $supervisor = $this->crearSupervisor();
        $otro = $this->crearSupervisor();
        $infra = $this->crearInfraestructura($supervisor);
        $operador = $this->crearOperador($infra);
        [$civil, $electrico, $ajeno] = [$this->contratista('Constructora Civil'), $this->contratista('Eléctrica Norte'), $this->contratista('Sin relación')];

        $this->actingAs($supervisor)->post(route('proyectos-infraestructura.store'), ['alcance' => 'existente', 'modalidad' => 'hibrida',
            'nombre' => 'Ampliación de la sala', 'infraestructura_id' => $infra->id, 'contratista_id' => $civil->id, 'contrato' => 'CT-001'])->assertSessionHasNoErrors();
        $p = ProyectoInfraestructura::query()->sole();
        $agregar = fn (array $d, $actor = null) => $this->actingAs($actor ?? $supervisor)->post(route('proyectos-infraestructura.contratistas.store', $p), $d);

        // El del alta queda en la lista; se agrega un segundo sin contrato. Otro Supervisor no gestiona el proyecto.
        $agregar(['contratista_id' => $electrico->id])->assertSessionHasNoErrors();
        $agregar(['contratista_id' => $electrico->id, 'contrato' => 'X'], $otro)->assertSessionHasErrors('estado');
        $this->assertSame(['Constructora Civil' => 'CT-001', 'Eléctrica Norte' => null],
            $p->fresh()->contratistas->mapWithKeys(fn ($c) => [$c->razon_social => $c->pivot->contrato])->all());
        $this->actingAs($supervisor)->get(route('proyectos-infraestructura.show', $p))->assertOk()
            ->assertSee('data-contratistas-proyecto', false)->assertSee('Sin contrato registrado')->assertSee('Eléctrica Norte');

        // Tareas de cada contratista; uno que no está en el proyecto se rechaza.
        $tarea = fn (array $d) => $this->actingAs($supervisor)->post(route('proyectos-infraestructura.tareas.store', $p), $d + ['ejecutor' => 'contratista', 'fecha_prevista' => '2026-03-10']);
        $tarea(['descripcion' => 'Obra civil', 'contratista_id' => $civil->id])->assertSessionHasNoErrors();
        $tarea(['descripcion' => 'Cableado', 'contratista_id' => $electrico->id])->assertSessionHasNoErrors();
        $tarea(['descripcion' => 'Intrusa', 'contratista_id' => $ajeno->id])->assertSessionHasErrors('contratista_id');
        $this->actingAs($supervisor)->post(route('proyectos-infraestructura.tareas.store', $p), ['descripcion' => 'Pruebas', 'ejecutor' => 'propio',
            'responsable_id' => $operador->id, 'fecha_prevista' => '2026-03-11'])->assertSessionHasNoErrors();

        // No se quita a quien tiene tareas; para iniciar, todos con contrato.
        $this->actingAs($supervisor)->delete(route('proyectos-infraestructura.contratistas.destroy', [$p, $electrico]))->assertSessionHasErrors('contratista_id');
        DB::table('proyectos_infraestructura')->where('id', $p->id)->update(['presupuesto_monto' => '1000.00']);
        $estado = fn (string $a) => $this->actingAs($supervisor)->patch(route('proyectos-infraestructura.estado', $p), ['accion' => $a]);
        $estado('planificar')->assertSessionHasNoErrors();
        $estado('iniciar')->assertSessionHasErrors(['estado' => 'Falta el contrato de: Eléctrica Norte.']);
        $agregar(['contratista_id' => $electrico->id, 'contrato' => 'CT-002'])->assertSessionHasNoErrors();
        $estado('iniciar')->assertSessionHasNoErrors();
        $this->assertSame('en_ejecucion', $p->fresh()->estado->value);
        $this->assertDatabaseHas('eventos_auditoria', ['accion' => 'proveedor.asignado_proyecto', 'entidad_id' => $electrico->id]);
        $this->assertDatabaseHas('eventos_auditoria', ['accion' => 'proveedor.contrato_proyecto', 'entidad_id' => $electrico->id]);
    }

    public function test_un_proyecto_interno_no_admite_contratistas_y_se_quita_uno_sin_tareas(): void
    {
        $supervisor = $this->crearSupervisor();
        $infra = $this->crearInfraestructura($supervisor);
        $c = $this->contratista('Constructora Civil');
        $this->actingAs($supervisor)->post(route('proyectos-infraestructura.store'), ['alcance' => 'existente', 'modalidad' => 'interna',
            'nombre' => 'Reordenar bodega', 'infraestructura_id' => $infra->id])->assertSessionHasNoErrors();
        $interno = ProyectoInfraestructura::query()->sole();
        $this->actingAs($supervisor)->post(route('proyectos-infraestructura.contratistas.store', $interno), ['contratista_id' => $c->id])->assertSessionHasErrors('contratista_id');

        $this->actingAs($supervisor)->post(route('proyectos-infraestructura.store'), ['alcance' => 'existente', 'modalidad' => 'externa',
            'nombre' => 'Pintura exterior', 'infraestructura_id' => $infra->id])->assertSessionHasNoErrors();
        $externo = ProyectoInfraestructura::query()->latest('id')->first();
        $this->actingAs($supervisor)->post(route('proyectos-infraestructura.contratistas.store', $externo), ['contratista_id' => $c->id])->assertSessionHasNoErrors();
        $this->actingAs($supervisor)->delete(route('proyectos-infraestructura.contratistas.destroy', [$externo, $c]))->assertSessionHasNoErrors();
        $this->assertSame(0, $externo->fresh()->contratistas()->count());
    }
}
