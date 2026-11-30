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
        // B-03 (D-04): el Administrador no ejerce gestión económica (presupuestos.gestionar).
        $this->assertSame(array_values(array_diff(array_keys(Rol::PERMISOS), ['actividades.ejecutar', 'operaciones.autorizar', 'tickets.atender', 'inspecciones.registrar', 'presupuestos.gestionar', 'proveedores.gestionar'])), array_keys(Rol::Administrador->permisos()));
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

    public function test_todos_consultan_operaciones_y_gestionan_administrador_y_supervisor(): void
    {
        foreach (Rol::cases() as $rol) {
            $this->assertTrue($rol->permite('operaciones.consultar'));
            $this->assertSame(in_array($rol, [Rol::Administrador, Rol::Supervisor], true), $rol->permite('operaciones.gestionar'));
        }
    }

    public function test_actividades_todos_consultan_gestionan_administrador_y_supervisor_y_ejecuta_el_operador(): void
    {
        foreach (Rol::cases() as $rol) {
            $this->assertTrue($rol->permite('actividades.consultar'));
            $this->assertSame(in_array($rol, [Rol::Administrador, Rol::Supervisor], true), $rol->permite('actividades.gestionar'));
            $this->assertSame($rol === Rol::Operador, $rol->permite('actividades.ejecutar'));
        }
    }

    public function test_recursos_todos_consultan_y_gestionan_administrador_y_supervisor(): void
    {
        foreach (Rol::cases() as $rol) {
            $this->assertTrue($rol->permite('recursos.consultar'));
            $this->assertSame(in_array($rol, [Rol::Administrador, Rol::Supervisor], true), $rol->permite('recursos.gestionar'));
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
