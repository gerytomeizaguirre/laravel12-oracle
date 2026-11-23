<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MigracionesM1Test extends TestCase
{
    public function test_las_migraciones_de_administracion_son_reversibles_y_conservan_datos(): void
    {
        // Solo SQLite en memoria (TestCase lo exige); nunca la base local.
        $this->artisan('migrate', ['--path' => 'database/migrations/0001_01_01_000000_create_users_table.php'])->assertSuccessful();
        $this->artisan('migrate', ['--path' => 'database/migrations/2026_11_23_000001_ampliar_users_para_m1.php'])->assertSuccessful();
        $this->artisan('migrate', ['--path' => 'database/migrations/2026_11_23_000002_crear_eventos_auditoria.php'])->assertSuccessful();

        DB::table('users')->insert([
            'name' => 'Existente', 'email' => 'existente@example.test', 'password' => 'hash', 'rol' => 'administrador', 'activo' => true,
        ]);

        $this->artisan('migrate', ['--path' => 'database/migrations/2026_11_24_000001_ampliar_m1_administracion_usuarios.php'])->assertSuccessful();
        $this->artisan('migrate', ['--path' => 'database/migrations/2026_11_24_000002_crear_invitaciones_usuario.php'])->assertSuccessful();
        $this->assertTrue(Schema::hasColumns('users', ['contrasena_pendiente', 'invitacion_enviada_at', 'creado_por_id']));
        $this->assertTrue(Schema::hasColumns('eventos_auditoria', ['actor_id', 'valores']));
        $this->assertTrue(Schema::hasTable('invitaciones_usuario'));
        $existente = DB::table('users')->where('email', 'existente@example.test')->first();
        $this->assertSame(['administrador', 1, 0], [$existente->rol, (int) $existente->activo, (int) $existente->contrasena_pendiente]);

        $this->artisan('migrate:rollback', ['--step' => 2])->assertSuccessful();
        $this->assertFalse(Schema::hasTable('invitaciones_usuario'));
        $this->assertFalse(Schema::hasColumn('users', 'contrasena_pendiente'));
        $this->assertFalse(Schema::hasColumn('eventos_auditoria', 'actor_id'));
        $this->assertSame(1, DB::table('users')->where('email', 'existente@example.test')->count());
    }
}
