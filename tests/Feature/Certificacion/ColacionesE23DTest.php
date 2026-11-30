<?php

namespace Tests\Feature\Certificacion;

use App\Actions\Proyectos\GestionarDesignacionContractual;
use App\Actions\Proyectos\GestionProveedores;
use App\Enums\FacultadContractual;
use App\Http\Controllers\Areas\AreaController;
use App\Models\Area;
use App\Models\Proceso;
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

    private ?Area $areaContractual = null;

    private ?Proceso $procesoContractual = null;

    private function proveedor(User $admin, string $razon): Proveedor
    {
        if ($this->gestorContractual === null) {
            $this->areaContractual = Area::factory()->create();
            $this->procesoContractual = (new Proceso)->forceFill([
                'codigo' => 'COL-D06', 'nombre' => 'Proceso contractual de colaciones',
                'area_id' => $this->areaContractual->id, 'activo' => true,
            ]);
            $this->procesoContractual->save();
            $this->gestorContractual = User::factory()->rol('supervisor')->create(['area_id' => $this->areaContractual->id]);
            $this->areaContractual->supervisores()->attach($this->gestorContractual->id);
            $this->procesoContractual->usuarios()->attach($this->gestorContractual->id, ['activo' => true]);
            app(GestionarDesignacionContractual::class)->designar($admin, [
                'user_id' => $this->gestorContractual->id, 'facultad' => FacultadContractual::Gestor->value,
                'area_id' => $this->areaContractual->id, 'proceso_id' => $this->procesoContractual->id,
                'vigente_desde' => now()->format('Y-m-d H:i:s'),
                'vigente_hasta' => now()->addYear()->format('Y-m-d H:i:s'),
                'motivo' => 'Designación contractual para comparar colaciones.',
            ]);
        }

        return app(GestionProveedores::class)->crear($this->gestorContractual, [
            'tipo' => 'empresa', 'area_id' => $this->areaContractual->id,
            'proceso_id' => $this->procesoContractual->id, 'razon_social' => $razon, 'nombre_comercial' => null,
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

    public function test_integrantes_con_el_mismo_nombre_no_se_repiten_ni_se_pierden_entre_paginas(): void
    {
        $admin = User::factory()->administrador()->create();
        $area = Area::factory()->create();
        // Nombres idénticos o iguales en utf8mb4_unicode_ci (tilde, mayúsculas): el orden por nombre empata.
        $ids = collect(['José Pérez', 'Jose Perez', 'JOSÉ PÉREZ'])->flatMap(fn ($n) => User::factory()->count(5)->rol('operador')
            ->create(['name' => $n, 'area_id' => $area->id])->modelKeys())->sort()->values();
        $vistos = collect();
        $paginas = (int) ceil($ids->count() / AreaController::INTEGRANTES_POR_PAGINA);
        for ($pagina = 1; $pagina <= $paginas; $pagina++) {
            $this->actingAs($admin)->get(route('areas.show', ['area' => $area, 'integrantes' => $pagina]))->assertOk()
                ->assertViewHas('integrantes', function ($lista) use ($vistos) {
                    $vistos->push(...$lista->pluck('id'));

                    return true;
                });
        }
        $this->assertSame($ids->all(), $vistos->sort()->values()->all());
        $this->assertSame($vistos->count(), $vistos->unique()->count());
    }
}
