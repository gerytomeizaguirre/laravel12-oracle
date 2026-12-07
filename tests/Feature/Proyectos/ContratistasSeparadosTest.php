<?php

namespace Tests\Feature\Proyectos;

use App\Models\Proveedor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Organizacion\ContextoInfraestructura;
use Tests\TestCase;

/** Ajuste del asesor: los contratistas de proyectos se registran y listan aparte de los proveedores de compras. */
class ContratistasSeparadosTest extends TestCase
{
    use ContextoInfraestructura, RefreshDatabase;

    private function registrar(User $actor, string $razon, string $clase): Proveedor
    {
        $this->actingAs($actor)->post(route('proveedores.store'), ['razon_social' => $razon, 'tipo' => 'empresa', 'clase' => $clase,
            'contacto_comercial' => 'Contacto', 'correo' => 'contacto@example.test', 'telefono' => '2222-0000',
            'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();

        return Proveedor::query()->where('razon_social', $razon)->firstOrFail();
    }

    public function test_proveedores_y_contratistas_por_separado(): void
    {
        $this->withoutVite();
        $admin = User::factory()->administrador()->create();
        $supervisor = $this->crearSupervisor();
        $infra = $this->crearInfraestructura($supervisor);
        $operador = $this->crearOperador($infra);

        $contratista = $this->registrar($admin, 'Constructora Norte', Proveedor::CONTRATISTA);
        $proveedor = $this->registrar($supervisor, 'Ferretería Central', Proveedor::PROVEEDOR);
        $this->assertSame(['contratista', 'proveedor'], [$contratista->clase, $proveedor->clase]);
        $this->assertStringStartsWith('CTR-', $contratista->codigo);
        $this->assertStringStartsWith('PRV-', $proveedor->codigo);

        $this->actingAs($admin)->get(route('proveedores.index', ['clase' => 'contratista']))->assertOk()
            ->assertSee('Constructora Norte')->assertDontSee('Ferretería Central')->assertSee('Nuevo contratista');
        $this->actingAs($supervisor)->get(route('proveedores.index'))->assertOk()
            ->assertSee('Ferretería Central')->assertDontSee('Constructora Norte');
        $this->actingAs($operador)->get(route('proveedores.index'))->assertForbidden();

        // El proyecto solo ofrece contratistas.
        $this->actingAs($admin)->get(route('proyectos-infraestructura.index'))->assertOk()
            ->assertSee('Constructora Norte')->assertDontSee('Ferretería Central');
        // El menú muestra las dos secciones.
        $html = $this->actingAs($admin)->get(route('proveedores.index', ['clase' => 'contratista']))->getContent();
        preg_match('/<nav aria-label="Navegación principal".*?<\/nav>/s', $html, $nav);
        preg_match_all('/<a [^>]*>(.*?)<\/a>/s', $nav[0], $textos);
        $textos = array_map(fn (string $t) => trim(html_entity_decode(strip_tags($t))), $textos[1]);
        $this->assertContains('Contratistas', $textos);
        $this->assertContains('Proveedores', $textos);
    }
}
