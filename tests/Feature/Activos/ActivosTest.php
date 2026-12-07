<?php

namespace Tests\Feature\Activos;

use App\Actions\Activos\CambiarHabilitacion;
use App\Actions\Activos\GuardarActivo;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoTecnico;
use App\Models\Activo;
use App\Models\InfraestructuraCritica;
use App\Models\TipoActivo;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Organizacion\ContextoInfraestructura;
use Tests\TestCase;

/** Versión reducida: el activo pertenece a una infraestructura crítica y tiene un tipo del catálogo común. */
class ActivosTest extends TestCase
{
    use ContextoInfraestructura, RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->administrador()->create();
    }

    private function datos(InfraestructuraCritica $infra, TipoActivo $tipo, array $cambios = []): array
    {
        return $cambios + ['codigo' => 'GEN-001', 'nombre' => 'Generador principal', 'infraestructura_id' => $infra->id,
            'tipo_activo_id' => $tipo->id, 'estado_tecnico' => 'operativo', 'activo' => '1',
            'descripcion' => 'Texto libre privado', 'especificaciones' => '500 kVA, 480 V'];
    }

    private function edicion(InfraestructuraCritica $infra, TipoActivo $tipo, array $cambios = []): array
    {
        return array_diff_key($this->datos($infra, $tipo, $cambios), ['codigo' => 1, 'activo' => 1]);
    }

    public function test_alta_minima_sin_marca_modelo_ni_serie(): void
    {
        $admin = $this->admin();
        $infra = $this->crearInfraestructura(null, ['nombre' => 'Planta eléctrica']);
        $tipo = $this->crearTipoActivo(['nombre' => 'Instalaciones eléctricas']);
        $this->actingAs($admin)->post(route('activos.store'), ['codigo' => ' tab-01 ', 'nombre' => 'Tablero general', 'infraestructura_id' => $infra->id,
            'tipo_activo_id' => $tipo->id, 'estado_tecnico' => 'operativo', 'activo' => '1', 'marca' => '', 'numero_serie' => ''])
            ->assertSessionHasNoErrors();
        $activo = Activo::query()->sole();
        $this->assertSame(['TAB-01', $infra->id, null, null, null, $admin->id], [$activo->codigo, (int) $activo->infraestructura_id, $activo->marca,
            $activo->modelo, $activo->numero_serie, $activo->creado_por_id]);
        $this->assertSame(EstadoTecnico::Operativo, $activo->estado_tecnico);
        $this->get(route('activos.show', $activo))->assertOk()
            ->assertSee(['TAB-01', 'Tablero general', 'Instalaciones eléctricas', 'Planta eléctrica', 'Historial de mantenimiento', 'Activo registrado']);
        $this->assertDatabaseHas('eventos_auditoria', ['entidad_tipo' => 'activo', 'entidad_id' => $activo->id, 'accion' => 'activo.creado', 'actor_id' => $admin->id]);
    }

    public function test_alta_completa_edicion_y_codigo_unico_permanente(): void
    {
        $admin = $this->admin();
        $supervisor = $this->crearSupervisor();
        $infra = $this->crearInfraestructura($supervisor);
        $tipo = $this->crearTipoActivo();
        $datos = $this->datos($infra, $tipo, ['ubicacion' => 'Nave C-14', 'marca' => 'ACME', 'modelo' => 'G500',
            'numero_serie' => 'SN-123', 'fecha_puesta_servicio' => '2024-05-10', 'responsable_id' => $supervisor->id]);
        $this->actingAs($admin)->post(route('activos.store'), $datos)->assertSessionHasNoErrors();
        $activo = Activo::query()->sole();
        $this->assertSame(['Nave C-14', '2024-05-10'], [$activo->ubicacion, $activo->fecha_puesta_servicio->toDateString()]);
        $this->get(route('activos.show', $activo))->assertOk()->assertSee(['ACME', 'SN-123', '10/05/2024', '500 kVA, 480 V']);

        $this->post(route('activos.store'), ['codigo' => 'gen-001'] + $datos)->assertSessionHasErrors('codigo');
        foreach (['G', '-GEN', 'GEN--1', 'GEN 1', 'GÉN'] as $codigo) {
            $this->post(route('activos.store'), ['codigo' => $codigo] + $datos)->assertSessionHasErrors('codigo');
        }
        $this->post(route('activos.store'), ['codigo' => 'GEN-002', 'fecha_puesta_servicio' => now()->addDays(3)->toDateString()] + $datos)
            ->assertSessionHasErrors('fecha_puesta_servicio');
        $this->post(route('activos.store'), ['codigo' => 'GEN-003', 'estado_tecnico' => 'dado_de_baja'] + $datos)->assertSessionHasErrors('estado_tecnico');
        $this->post(route('activos.store'), ['codigo' => 'GEN-004', 'creado_por_id' => 1, 'recurso_id' => 1] + $datos)->assertSessionHasErrors(['creado_por_id', 'recurso_id']);
        // Áreas, procesos y subáreas ya no existen: enviarlos se rechaza.
        $this->post(route('activos.store'), ['codigo' => 'GEN-005', 'proceso_id' => 1, 'subarea_id' => 1] + $datos)->assertSessionHasErrors(['proceso_id', 'subarea_id']);

        $this->from(route('activos.edit', $activo))->put(route('activos.update', $activo), ['codigo' => 'OTRO', 'activo' => '0'] + $datos)
            ->assertSessionHasErrors(['codigo', 'activo']);
        $this->get(route('activos.edit', $activo))->assertSee('El código es permanente y no se puede modificar.');
        $sinFijos = array_diff_key($datos, ['codigo' => 1, 'activo' => 1]);
        $this->put(route('activos.update', $activo), ['nombre' => 'Generador de respaldo', 'marca' => null] + $sinFijos)
            ->assertRedirect(route('activos.show', $activo));
        $activo->refresh();
        $this->assertSame(['GEN-001', 'Generador de respaldo', null], [$activo->codigo, $activo->nombre, $activo->marca]);
        $this->assertSame(1, Activo::count());
        $eventos = DB::table('eventos_auditoria')->where('entidad_tipo', 'activo')->get();
        $this->assertSame(['activo.creado', 'activo.actualizado'], $eventos->pluck('accion')->all());
        foreach (['Texto libre privado', '500 kVA', 'Nave C-14', 'ACME', 'SN-123', 'Generador'] as $texto) {
            $this->assertStringNotContainsString($texto, $eventos->toJson());
        }
    }

    public function test_infraestructura_y_tipo_obligatorios_y_existentes_aunque_se_manipulen(): void
    {
        $infra = $this->crearInfraestructura();
        $tipo = $this->crearTipoActivo();
        $this->actingAs($this->admin());
        $this->post(route('activos.store'), array_diff_key($this->datos($infra, $tipo), ['infraestructura_id' => 1]))->assertSessionHasErrors('infraestructura_id');
        $this->post(route('activos.store'), array_diff_key($this->datos($infra, $tipo), ['tipo_activo_id' => 1]))->assertSessionHasErrors('tipo_activo_id');
        $this->post(route('activos.store'), $this->datos($infra, $tipo, ['infraestructura_id' => 99999]))->assertSessionHasErrors('infraestructura_id');
        $this->post(route('activos.store'), $this->datos($infra, $tipo, ['tipo_activo_id' => 99999]))->assertSessionHasErrors('tipo_activo_id');
        $this->assertDatabaseCount('activos', 0);
        $this->assertDatabaseCount('eventos_auditoria', 0);
    }

    public function test_infraestructura_dada_de_baja_no_admite_nuevos_activos_pero_conserva_los_existentes(): void
    {
        $infra = $this->crearInfraestructura();
        $baja = $this->crearInfraestructura(null, ['estado' => 'dada_de_baja']);
        $tipo = $this->crearTipoActivo();
        $existente = $this->crearActivo($infra, $tipo);
        $this->actingAs($this->admin());

        $this->post(route('activos.store'), $this->datos($baja, $tipo))->assertSessionHasErrors('infraestructura_id');

        // La infraestructura y el tipo del activo existente pasan a baja o inactivo: se conserva y puede editarse sin moverlo.
        $infra->forceFill(['estado' => 'dada_de_baja'])->save();
        $tipo->forceFill(['activo' => false])->save();
        $editar = $this->edicion($infra, $tipo, ['nombre' => 'Corregido']);
        $this->put(route('activos.update', $existente), $editar)->assertSessionHasNoErrors();
        $fresco = $existente->fresh();
        $this->assertSame([$infra->id, $tipo->id, 'Corregido', true], [(int) $fresco->infraestructura_id, $fresco->tipo_activo_id, $fresco->nombre, $fresco->activo]);
        $this->get(route('activos.show', $existente))->assertOk()->assertSee('La infraestructura está dada de baja');
        // Pero no puede moverse a otra infraestructura dada de baja ni tomar un tipo inactivo distinto.
        $this->put(route('activos.update', $existente), ['infraestructura_id' => $baja->id] + $editar)->assertSessionHasErrors('infraestructura_id');
        $otroTipo = $this->crearTipoActivo(['activo' => false]);
        $this->put(route('activos.update', $existente), ['tipo_activo_id' => $otroTipo->id] + $editar)->assertSessionHasErrors('tipo_activo_id');
        $this->assertDatabaseCount('activos', 1);
    }

    public function test_cambiar_de_infraestructura_queda_auditado(): void
    {
        $origen = $this->crearInfraestructura();
        $destino = $this->crearInfraestructura();
        $tipo = $this->crearTipoActivo();
        $activo = $this->crearActivo($origen, $tipo);
        $this->actingAs($this->admin())->put(route('activos.update', $activo), $this->edicion($destino, $tipo))->assertSessionHasNoErrors();
        $this->assertSame($destino->id, (int) $activo->fresh()->infraestructura_id);
        $valores = json_decode(DB::table('eventos_auditoria')->where('accion', 'activo.actualizado')->value('valores'), true);
        $this->assertEquals(['antes' => $origen->id, 'despues' => $destino->id], $valores['infraestructura_id']);
    }

    public function test_estado_tecnico_y_administrativo_son_independientes(): void
    {
        $admin = $this->admin();
        $infra = $this->crearInfraestructura();
        $tipo = $this->crearTipoActivo();
        $activo = $this->crearActivo($infra, $tipo);

        $this->actingAs($admin)->put(route('activos.update', $activo), $this->edicion($infra, $tipo, ['estado_tecnico' => 'averiado']))->assertSessionHasNoErrors();
        $this->assertSame(EstadoTecnico::Averiado, $activo->fresh()->estado_tecnico);
        $this->assertTrue($activo->fresh()->activo);
        $evento = DB::table('eventos_auditoria')->where('accion', 'activo.estado_tecnico')->sole();
        $this->assertSame(['antes' => 'operativo', 'despues' => 'averiado'], json_decode($evento->valores, true)['estado_tecnico']);
        // Averiado sigue disponible para un correctivo.
        $this->assertSame([$activo->id], Activo::query()->seleccionablesPara($admin, $infra)->pluck('id')->all());
        $this->get(route('activos.show', $activo))->assertSee('Equipo averiado: sigue habilitado');

        $this->patch(route('activos.desactivar', $activo))->assertSessionHasNoErrors();
        $this->assertFalse($activo->fresh()->activo);
        $this->assertSame(EstadoTecnico::Averiado, $activo->fresh()->estado_tecnico);
        $this->assertSame(0, Activo::query()->seleccionablesPara($admin, $infra)->count());
        $this->get(route('activos.show', $activo))->assertOk()->assertSee('Activo inactivo en el catálogo');

        // No se reactiva mientras su infraestructura está dada de baja.
        $infra->forceFill(['estado' => 'dada_de_baja'])->save();
        $this->patch(route('activos.activar', $activo))->assertSessionHasErrors('estado');
        $infra->forceFill(['estado' => 'operativa'])->save();
        $this->patch(route('activos.activar', $activo))->assertSessionHasNoErrors();
        $this->assertTrue($activo->fresh()->activo);
        // Con la infraestructura dada de baja deja de ser seleccionable sin cambiar su estado propio.
        $infra->forceFill(['estado' => 'dada_de_baja'])->save();
        $this->assertSame(0, Activo::query()->seleccionablesPara($admin)->count());
        $this->assertTrue($activo->fresh()->activo);
        $this->assertSame(['activo.estado_tecnico', 'activo.desactivado', 'activo.activado'],
            DB::table('eventos_auditoria')->where('entidad_tipo', 'activo')->orderBy('id')->pluck('accion')->all());
    }

    public static function lectores(): array
    {
        return [['supervisor'], ['operador']];
    }

    #[DataProvider('lectores')]
    public function test_lectores_consultan_solo_activos_de_su_infraestructura_y_no_modifican(string $rol): void
    {
        $tipo = $this->crearTipoActivo();
        $propia = $this->crearInfraestructura();
        $ajena = $this->crearInfraestructura();
        $usuario = $rol === 'supervisor' ? $this->crearSupervisor() : $this->crearOperador($propia);
        if ($rol === 'supervisor') {
            $propia->supervisores()->attach($usuario->id);
        }
        $visible = $this->crearActivo($propia, $tipo, ['nombre' => 'Equipo permitido']);
        $oculto = $this->crearActivo($ajena, $tipo, ['nombre' => 'Equipo secreto']);

        $this->actingAs($usuario)->get(route('activos.index'))->assertOk()->assertSee('Equipo permitido')
            ->assertDontSee('Equipo secreto')->assertDontSee('+ Registrar activo');
        $this->get(route('activos.show', $visible))->assertOk()->assertDontSee('Editar ficha');
        $this->get(route('activos.show', $oculto))->assertForbidden();
        foreach (['activos.create' => [], 'activos.edit' => [$visible]] as $ruta => $p) {
            $this->get(route($ruta, $p))->assertForbidden();
        }
        $this->post(route('activos.store'), $this->datos($propia, $tipo))->assertForbidden();
        $this->put(route('activos.update', $visible), ['nombre' => 'Ataque'])->assertForbidden();
        $this->patch(route('activos.desactivar', $visible))->assertForbidden();
        $this->patch(route('activos.activar', $oculto))->assertForbidden();
        $this->assertDatabaseCount('eventos_auditoria', 0);
        $this->assertSame([$visible->id], Activo::query()->visiblePara($usuario)->pluck('id')->all());

        // Dejar la infraestructura retira la visibilidad.
        $rol === 'supervisor' ? $propia->supervisores()->detach($usuario->id) : $usuario->infraestructuras()->sync([$ajena->id]);
        $this->get(route('activos.show', $visible))->assertForbidden();
        $this->expectException(AuthorizationException::class);
        app(GuardarActivo::class)->ejecutar($usuario->fresh(), $this->datos($propia, $tipo));
    }

    public function test_anonimo_y_cuentas_inactivas_no_acceden(): void
    {
        $activo = $this->crearActivo($this->crearInfraestructura());
        $this->get(route('activos.index'))->assertRedirect(route('login'));
        $this->get(route('activos.show', $activo))->assertRedirect(route('login'));
        $inactivo = User::factory()->administrador()->inactivo()->create();
        $this->actingAs($inactivo)->get(route('activos.show', $activo))->assertRedirect(route('login'));
        $this->assertSame(0, Activo::query()->visiblePara($inactivo)->count());
    }

    public function test_listado_filtra_pagina_y_cuenta_solo_dentro_del_alcance(): void
    {
        $propia = $this->crearInfraestructura(null, ['codigo' => 'INF-PROPIA']);
        $ajena = $this->crearInfraestructura(null, ['codigo' => 'INF-SECRETA', 'nombre' => 'Infraestructura secreta']);
        $bomba = $this->crearTipoActivo(['nombre' => 'Bombas de agua']);
        $servidor = $this->crearTipoActivo(['nombre' => 'Servidores secretos']);
        for ($i = 1; $i <= 17; $i++) {
            $this->crearActivo($propia, $bomba, ['codigo' => sprintf('BOM-%03d', $i),
                'estado_tecnico' => $i === 1 ? 'averiado' : 'operativo', 'activo' => $i !== 2, 'numero_serie' => $i === 5 ? 'SERIE-XYZ' : null]);
        }
        $this->crearActivo($ajena, $servidor, ['codigo' => 'SRV-001', 'estado_tecnico' => 'averiado']);
        $operador = $this->crearOperador($propia);

        $this->actingAs($operador)->get(route('activos.index'))->assertOk()->assertSee('Mostrando 1–15 de 17 activos')
            ->assertSee('Bombas de agua')->assertDontSee('Infraestructura secreta')->assertDontSee('Servidores secretos')
            ->assertViewHas('contadores', fn ($c) => $c['total'] === 17 && $c['averiado'] === 1 && $c['inactivos'] === 1 && $c['operativo'] === 15);
        $this->get(route('activos.index', ['page' => 2]))->assertSee('BOM-017');
        $this->get(route('activos.index', ['q' => 'serie-xyz']))->assertSee('BOM-005')->assertDontSee('BOM-004');
        $this->get(route('activos.index', ['estado_tecnico' => 'averiado']))->assertSee('BOM-001')->assertDontSee('SRV-001')->assertDontSee('BOM-003');
        $this->get(route('activos.index', ['estado' => 'inactivos']))->assertSee('BOM-002')->assertDontSee('BOM-003');
        $this->get(route('activos.index', ['tipo_activo_id' => $servidor->id]))->assertSee('No hay activos para mostrar');
        $this->get(route('activos.index', ['infraestructura_id' => $ajena->id]))->assertSee('No hay activos para mostrar');
        $this->get(route('activos.index', ['estado_tecnico' => 'roto']))->assertSessionHasErrors('estado_tecnico');
    }

    public function test_historial_solo_para_admin_y_advertencia_de_responsable_sin_acceso(): void
    {
        $admin = $this->admin();
        $infra = $this->crearInfraestructura();
        $supervisor = $this->crearSupervisor(['name' => 'Responsable Sin Acceso']);
        $activo = app(GuardarActivo::class)->ejecutar($admin, $this->datos($infra, $this->crearTipoActivo(), ['responsable_id' => $supervisor->id]));

        $this->actingAs($supervisor)->get(route('activos.show', $activo))->assertForbidden();
        $this->actingAs($admin)->get(route('activos.show', $activo))->assertSee('data-aviso-responsable', false)->assertSee('Activo registrado');
        // Al supervisar la infraestructura del activo deja de faltarle acceso; aun así no ve el historial de cambios.
        $infra->supervisores()->attach($supervisor->id);
        $this->get(route('activos.show', $activo))->assertDontSee('data-aviso-responsable', false)->assertSee('Historial de cambios');
        $this->actingAs($supervisor)->get(route('activos.show', $activo))->assertOk()->assertDontSee('Historial de cambios');
    }

    public function test_un_fallo_de_auditoria_revierte_alta_y_cambio_de_estado(): void
    {
        $admin = $this->admin();
        $infra = $this->crearInfraestructura();
        $tipo = $this->crearTipoActivo();
        $activo = $this->crearActivo($infra, $tipo);
        $this->mock(RegistrarAuditoria::class)->shouldReceive('registrarActivos')->twice()->andThrow(new \RuntimeException('Fallo'));
        foreach ([fn () => app(GuardarActivo::class)->ejecutar($admin, $this->datos($infra, $tipo)),
            fn () => app(CambiarHabilitacion::class)->ejecutar($admin, $activo, false)] as $accion) {
            try {
                $accion();
                $this->fail('Debía revertir');
            } catch (\RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertDatabaseCount('activos', 1);
        $this->assertTrue($activo->fresh()->activo);
    }
}
