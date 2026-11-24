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
        $this->assertSame(array_keys(Rol::PERMISOS), array_keys(Rol::Administrador->permisos()));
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

    public function test_permisos_desconocidos_se_deniegan(): void
    {
        foreach (Rol::cases() as $rol) {
            $this->assertFalse($rol->permite('operaciones.crear'));
            $this->assertFalse($rol->permite(''));
        }
    }
}
