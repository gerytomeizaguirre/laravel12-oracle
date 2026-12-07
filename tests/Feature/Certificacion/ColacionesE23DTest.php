<?php

namespace Tests\Feature\Certificacion;

use App\Actions\Proyectos\GestionProveedores;
use App\Models\Area;
use App\Models\InfraestructuraCritica;
use App\Models\Proveedor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * E2.3D (P6) — comparaciones de texto que deciden duplicados, búsquedas y paginación (SQLite :memory:).
 *
 * Los resultados equivalentes en Percona (utf8mb4_unicode_ci) se obtuvieron en el laboratorio con la misma vía real:
 * allí también se rechazan las variantes con tildes o en forma NFD. Aquí se prueba lo que debe coincidir en ambos
 * motores (mayúsculas, espacios, correos, códigos) y se deja constancia de lo que solo depende de la colación.
 */
class ColacionesE23DTest extends TestCase
{
    use RefreshDatabase;

    private ?User $gestorContractual = null;

    private function proveedor(User $admin, string $razon): Proveedor
    {
        if ($this->gestorContractual === null) {
            $this->gestorContractual = User::factory()->rol('supervisor')->create();
            $infraestructura = new InfraestructuraCritica;
            $infraestructura->forceFill(['codigo' => 'COL-INF', 'nombre' => 'Infraestructura de colaciones', 'criticidad' => 'alta', 'estado' => 'operativa',
                'supervisor_id' => $this->gestorContractual->id, 'area_id' => Area::factory()->create()->id])->save();
        }

        return app(GestionProveedores::class)->crear($this->gestorContractual, [
            'tipo' => 'empresa', 'razon_social' => $razon, 'nombre_comercial' => null,
            'identificador_registral' => null, 'contacto_comercial' => 'Contacto', 'correo' => 'Compras@Proveedor.test',
            'telefono' => '0000-0000', 'direccion' => null, 'token_envio' => (string) Str::uuid()]);
    }

    public function test_razon_social_duplicada_por_mayusculas_o_espacios_se_rechaza_en_cualquier_motor(): void
    {
        $admin = User::factory()->administrador()->create();
        $this->proveedor($admin, 'Distribuidora José Pérez S.A.');
        foreach (['DISTRIBUIDORA JOSÉ PÉREZ S.A.', '  Distribuidora   José Pérez S.A. '] as $variante) {
            try {
                $this->proveedor($admin, $variante);
                $this->fail("Se admitió {$variante}");
            } catch (ValidationException $e) {
                $this->assertSame('La razón social ya está registrada.', $e->validator->errors()->first('razon_social'));
            }
        }
        // El correo del proveedor se guarda en minúsculas: la comparación no depende de la colación.
        $this->assertSame('compras@proveedor.test', Proveedor::query()->sole()->correo);
    }

    public function test_variante_con_tildes_depende_de_la_colacion_y_sqlite_la_admite(): void
    {
        // Percona (utf8mb4_unicode_ci) rechaza esta variante con «La razón social ya está registrada.» (laboratorio
        // E2.3D, vía real). SQLite compara bytes y la admite. Si se decide unificar (propuesta E2.3D), esta prueba cambia.
        $admin = User::factory()->administrador()->create();
        $this->proveedor($admin, 'Distribuidora José Pérez S.A.');
        $this->proveedor($admin, 'Distribuidora Jose Perez S.A.');
        $this->assertSame(2, Proveedor::query()->count());
    }

    public function test_correo_de_usuario_se_normaliza_y_su_unicidad_no_depende_de_mayusculas(): void
    {
        $admin = User::factory()->administrador()->create();
        $area = Area::factory()->create();
        User::factory()->create(['email' => 'ana.lopez@sigo.test']);
        $this->actingAs($admin)->post(route('usuarios.store'), ['name' => 'Ana López', 'email' => 'Ana.Lopez@SIGO.test',
            'rol' => 'operador', 'area_id' => $area->id, 'activo' => '1'])->assertSessionHasErrors('email');
        $this->assertSame(1, User::query()->where('email', 'ana.lopez@sigo.test')->count());
        // El mutador del modelo también normaliza: el valor guardado nunca depende de la colación.
        $this->assertSame('mixto@sigo.test', User::factory()->create(['email' => '  MiXto@Sigo.Test '])->email);
    }
}
