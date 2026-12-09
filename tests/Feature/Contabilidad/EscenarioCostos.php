<?php

namespace Tests\Feature\Contabilidad;

use App\Models\Activo;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Moneda;
use App\Models\Proveedor;
use App\Models\User;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Feature\Organizacion\ContextoInfraestructura;

/**
 * Plan v4: escenario común de costos. Infraestructura A (Supervisor Laura, operadores Juan Q 120/h y Ana Q 90/h) e
 * infraestructura B ajena (otro Supervisor y operador), un activo en cada una y un Administrador.
 */
trait EscenarioCostos
{
    use ContextoInfraestructura;

    protected User $admin;

    protected User $supervisor;

    protected User $supervisorAjeno;

    protected User $juan;

    protected User $ana;

    protected User $operadorAjeno;

    protected InfraestructuraCritica $infra;

    protected InfraestructuraCritica $infraAjena;

    protected Activo $activo;

    protected Activo $activoAjeno;

    protected function prepararEscenarioCostos(): void
    {
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::create(2026, 3, 2, 9, 0, 0, Zona::ZONA));
        $this->admin = User::factory()->administrador()->create(['name' => 'Ana Admin']);
        (new Moneda)->forceFill(['codigo' => 'GTQ', 'nombre' => 'Quetzal', 'activo' => true, 'creado_por_id' => $this->admin->id])->save();
        $this->supervisor = $this->crearSupervisor(['name' => 'Laura Supervisora']);
        $this->supervisorAjeno = $this->crearSupervisor(['name' => 'Supervisor ajeno']);
        $this->infra = $this->crearInfraestructura($this->supervisor, ['codigo' => 'INF-A', 'nombre' => 'Planta A']);
        $this->infraAjena = $this->crearInfraestructura($this->supervisorAjeno, ['codigo' => 'INF-B', 'nombre' => 'Planta B']);
        $this->juan = $this->crearOperador($this->infra, ['name' => 'Juan Pérez']);
        $this->ana = $this->crearOperador($this->infra, ['name' => 'Ana López']);
        $this->operadorAjeno = $this->crearOperador($this->infraAjena, ['name' => 'Operador ajeno']);
        $this->juan->forceFill(['tarifa_hora' => '120.00'])->save();
        $this->ana->forceFill(['tarifa_hora' => '90.00'])->save();
        $tipo = $this->crearTipoActivo(['nombre' => 'Aires Acondicionados']);
        $this->activo = $this->crearActivo($this->infra, $tipo, ['codigo' => 'AA-01', 'nombre' => 'Aire acondicionado 01']);
        $this->activoAjeno = $this->crearActivo($this->infraAjena, $tipo, ['codigo' => 'AA-99', 'nombre' => 'Aire ajeno']);
    }

    protected function contratista(string $razon = 'Climatización S.A.', string $clase = Proveedor::CONTRATISTA): Proveedor
    {
        if ($existente = Proveedor::query()->where('razon_clave', mb_strtolower($razon))->first()) {
            return $existente;
        }
        $c = (new Proveedor)->forceFill(['codigo' => 'CTR-'.Str::upper(Str::random(5)), 'clase' => $clase, 'token_envio' => (string) Str::uuid(),
            'razon_social' => $razon, 'razon_clave' => mb_strtolower($razon), 'contacto_comercial' => 'Contacto', 'correo' => 'c@example.test',
            'telefono' => '555', 'activo' => true, 'tipo' => 'empresa', 'creado_por_id' => $this->admin->id]);
        $c->save();

        return $c;
    }

    protected function mantenimientoDe(Activo $activo, User $supervisor, string $tipo = 'preventivo', string $nombre = 'Preventivo mensual'): Mantenimiento
    {
        $datos = ['activo_id' => $activo->id, 'tipo' => $tipo, 'nombre' => $nombre, 'fecha_programada' => now(Zona::ZONA)->toDateString()];
        if ($tipo === 'preventivo') {
            $datos['periodicidad'] = 'mensual';
        }
        $this->actingAs($supervisor)->post(route('mantenimientos.store'), $datos)->assertSessionHasNoErrors();

        return Mantenimiento::query()->latest('id')->firstOrFail();
    }
}
