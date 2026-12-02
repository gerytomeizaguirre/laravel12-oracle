<?php

namespace Tests\Unit;

use App\Enums\Rol;
use PHPUnit\Framework\TestCase;

class RolTest extends TestCase
{
    public function test_existen_exactamente_los_cuatro_roles_fijos(): void
    {
        $this->assertSame(['administrador', 'supervisor', 'operador', 'auditor'], array_column(Rol::cases(), 'value'));
    }

    public function test_perfil_propio_para_todos_y_administracion_solo_para_administrador(): void
    {
        foreach (Rol::cases() as $rol) {
            foreach (['perfil.ver', 'perfil.actualizar', 'perfil.contrasena'] as $permiso) {
                $this->assertTrue($rol->permite($permiso));
            }
            $this->assertSame($rol === Rol::Administrador, $rol->permite('usuarios.administrar'));
        }
    }

    public function test_lista_de_permisos_y_descripciones_coincide_con_permite(): void
    {
        // Cada permiso descrito lo concede al menos un rol; ejecución y atención técnica son del Operador.
        $concedidos = array_unique(array_merge(...array_map(fn (Rol $r) => array_keys($r->permisos()), Rol::cases())));
        $this->assertEqualsCanonicalizing(array_keys(Rol::PERMISOS), $concedidos);
        // M5.3: operaciones.autorizar es exclusivo del Supervisor (ser Administrador no concede aprobar).
        // Fase 5: el Administrador gestiona las plantillas, pero no registra inspecciones (inspecciones.registrar).
        // B-03/B-23: el Administrador no gestiona ni consulta detalle económico.
        // B-22/B-30 (D-02 §2.4, D-07 §4.4.1): no gestiona órdenes ni actividades ni hace triage de tickets por su rol.
        // Ronda 1 (decisión 5; B-30/B-17): tampoco recursos físicos, planes preventivos, proyectos ni contratos; conserva
        // la custodia de M9 (recursos.custodia) y la regularización de alcance de proveedores históricos (B-31).
        $this->assertSame(array_values(array_diff(array_keys(Rol::PERMISOS), ['operaciones.gestionar', 'actividades.gestionar', 'actividades.ejecutar', 'operaciones.autorizar', 'recursos.gestionar', 'mantenimiento.gestionar', 'tickets.gestionar', 'tickets.supervisar', 'tickets.atender', 'proyectos.gestionar', 'contratos.gestionar', 'inspecciones.registrar', 'presupuestos.gestionar', 'presupuestos.consultar', 'proveedores.gestionar'])), array_keys(Rol::Administrador->permisos()));
        foreach (['operaciones.gestionar', 'actividades.gestionar', 'tickets.gestionar', 'tickets.supervisar', 'recursos.gestionar', 'mantenimiento.gestionar', 'proyectos.gestionar', 'contratos.gestionar'] as $operativo) {
            $this->assertSame([Rol::Supervisor], array_values(array_filter(Rol::cases(), fn (Rol $r) => $r->permite($operativo))), $operativo);
        }
        foreach (['recursos.custodia', 'proveedores.regularizar'] as $administrativo) {
            $this->assertSame([Rol::Administrador], array_values(array_filter(Rol::cases(), fn (Rol $r) => $r->permite($administrativo))), $administrativo);
        }
        foreach (['operaciones.gestionar', 'actividades.gestionar', 'tickets.gestionar', 'tickets.supervisar'] as $operativo) {
            $this->assertSame([Rol::Supervisor], array_values(array_filter(Rol::cases(), fn (Rol $r) => $r->permite($operativo))), $operativo);
        }
        $this->assertTrue(Rol::Operador->permite('tickets.atender'));
        $this->assertFalse(Rol::Auditor->permite('tickets.supervisar'));
        $this->assertArrayNotHasKey('usuarios.administrar', Rol::Auditor->permisos());
        foreach (Rol::cases() as $rol) {
            $this->assertNotSame('', $rol->descripcion());
        }
        $this->assertSame(['administrador', 'supervisor', 'operador', 'auditor'], Rol::valores());
    }

    public function test_todos_consultan_areas_y_solo_administrador_las_administra(): void
    {
        foreach (Rol::cases() as $rol) {
            $this->assertTrue($rol->permite('areas.consultar'));
            $this->assertSame($rol === Rol::Administrador, $rol->permite('areas.administrar'));
        }
    }

    /** B-30: gestionar órdenes es operativo; solo el Supervisor (el Administrador conserva la consulta). */
    public function test_todos_consultan_operaciones_y_solo_el_supervisor_las_gestiona(): void
    {
        foreach (Rol::cases() as $rol) {
            $this->assertTrue($rol->permite('operaciones.consultar'));
            $this->assertSame($rol === Rol::Supervisor, $rol->permite('operaciones.gestionar'));
        }
    }

    /** B-30: gestionar actividades es operativo; solo el Supervisor. */
    public function test_actividades_todos_consultan_gestiona_el_supervisor_y_ejecuta_el_operador(): void
    {
        foreach (Rol::cases() as $rol) {
            $this->assertTrue($rol->permite('actividades.consultar'));
            $this->assertSame($rol === Rol::Supervisor, $rol->permite('actividades.gestionar'));
            $this->assertSame($rol === Rol::Operador, $rol->permite('actividades.ejecutar'));
        }
    }

    /** B-30/D-12 §3.4: todos consultan; gestiona el Supervisor y el Administrador solo asigna la custodia. */
    public function test_recursos_todos_consultan_gestiona_el_supervisor_y_custodia_el_administrador(): void
    {
        foreach (Rol::cases() as $rol) {
            $this->assertTrue($rol->permite('recursos.consultar'));
            $this->assertSame($rol === Rol::Supervisor, $rol->permite('recursos.gestionar'));
            $this->assertSame($rol === Rol::Administrador, $rol->permite('recursos.custodia'));
        }
    }

    public function test_solo_el_supervisor_tiene_la_capacidad_de_autorizar_ordenes(): void
    {
        foreach (Rol::cases() as $rol) {
            $this->assertSame($rol === Rol::Supervisor, $rol->permite('operaciones.autorizar'));
        }
    }

    public function test_permisos_desconocidos_se_deniegan(): void
    {
        foreach (Rol::cases() as $rol) {
            $this->assertFalse($rol->permite('operaciones.crear'));
            $this->assertFalse($rol->permite(''));
        }
    }
}
