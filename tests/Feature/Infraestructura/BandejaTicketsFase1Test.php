<?php

namespace Tests\Feature\Infraestructura;

use App\Models\Activo;
use App\Models\Area;
use App\Models\InfraestructuraCritica;
use App\Models\Proceso;
use App\Models\ReportePublico;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/** Fase 1, bloque D: bandeja única de Tickets con filtros por origen y por estado, sin ampliar el alcance. */
class BandejaTicketsFase1Test extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    private User $admin;

    private User $supervisor;

    private User $operador;

    private Proceso $elec;

    private Activo $activo;

    private Activo $ajeno;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('privado');
        $this->admin = User::factory()->administrador()->create();
        $area = Area::factory()->create();
        $otraArea = Area::factory()->create();
        $this->elec = $this->proceso(['codigo' => 'ELEC', 'area_id' => $area->id]);
        $hidro = $this->proceso(['codigo' => 'HIDRO', 'area_id' => $otraArea->id]);
        $tipo = $this->tipo([$this->elec, $hidro]);
        $this->supervisor = User::factory()->rol('supervisor')->create(['area_id' => $area->id]);
        $area->supervisores()->attach($this->supervisor->id);
        $this->operador = User::factory()->rol('operador')->create(['area_id' => $area->id]);
        foreach ([$this->supervisor, $this->operador] as $u) {
            $this->elec->usuarios()->attach($u, ['activo' => true]);
        }
        $infra = new InfraestructuraCritica;
        $infra->forceFill(['codigo' => 'INF-1', 'nombre' => 'Planta', 'area_id' => $area->id, 'criticidad' => 'alta', 'estado' => 'operativa', 'creado_por_id' => $this->admin->id])->save();
        $this->activo = $this->activo($this->elec, $tipo, ['codigo' => 'PLT-1', 'infraestructura_id' => $infra->id]);
        $this->ajeno = $this->activo($hidro, $tipo, ['codigo' => 'BOMBA-9']);
    }

    private function ticket(string $titulo): Ticket
    {
        $this->actingAs($this->operador)->post(route('tickets.store'), ['tipo' => 'falla', 'titulo' => $titulo,
            'descripcion' => 'El equipo perdió alimentación eléctrica durante la operación.', 'proceso_id' => $this->elec->id,
            'subarea_id' => '', 'activo_id' => '', 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();

        return Ticket::query()->latest('id')->firstOrFail();
    }

    private function reporte(Activo $activo, string $descripcion, string $estado = 'recibido'): ReportePublico
    {
        $r = new ReportePublico;
        $r->forceFill(['codigo' => 'QR-'.Str::upper(Str::random(6)), 'activo_id' => $activo->id, 'descripcion' => $descripcion, 'estado' => $estado])->save();

        return $r;
    }

    private function codigos(string $bandeja, User $u): string
    {
        return $this->contenidoPrincipal($this->actingAs($u)->get(route('tickets.index', ['bandeja' => $bandeja]))->assertOk());
    }

    public function test_bandeja_unica_con_filtros_por_origen_y_estado(): void
    {
        $abierto = $this->ticket('Tablero sin energía');
        $cerrado = $this->ticket('Luminaria apagada');
        $cerrado->forceFill(['estado' => 'cerrado'])->save();
        $recibido = $this->reporte($this->activo, 'La planta hace un ruido extraño');
        $enAtencion = $this->reporte($this->activo, 'Fuga de aceite en la base', 'en_atencion');
        $rechazado = $this->reporte($this->activo, 'Reporte sin fundamento', 'rechazado');
        $deOtraArea = $this->reporte($this->ajeno, 'Bomba de otra área detenida');

        $esperado = [
            'todos' => [$abierto, $cerrado, $recibido, $enAtencion, $rechazado],
            'internos' => [$abierto, $cerrado],
            'qr' => [$recibido, $enAtencion, $rechazado],
            'pendientes' => [$abierto, $recibido],
            'en_atencion' => [$enAtencion],
            'cerrados' => [$cerrado, $rechazado],
        ];
        $todos = [$abierto, $cerrado, $recibido, $enAtencion, $rechazado];
        foreach ($esperado as $bandeja => $incluidos) {
            $html = $this->codigos($bandeja, $this->supervisor);
            foreach ($todos as $m) {
                in_array($m, $incluidos, true)
                    ? $this->assertStringContainsString($m->codigo, $html, "{$bandeja} debe incluir {$m->codigo}")
                    : $this->assertStringNotContainsString($m->codigo, $html, "{$bandeja} no debe incluir {$m->codigo}");
            }
            // El alcance no se amplía: nunca aparece el reporte de un activo de otra área.
            $this->assertStringNotContainsString($deOtraArea->codigo, $html);
        }
        $html = $this->codigos('todos', $this->supervisor);
        $this->assertStringContainsString('Reportado por QR', $html);
        $this->assertStringContainsString('Interno', $html);
        foreach (['Todos', 'Internos', 'Reportados por QR', 'Pendientes', 'En atención', 'Cerrados'] as $filtro) {
            $this->assertStringContainsString('>'.$filtro.'</a>', $html);
        }

        // Búsqueda dentro de la bandeja.
        $html = $this->contenidoPrincipal($this->actingAs($this->supervisor)->get(route('tickets.index', ['bandeja' => 'todos', 'q' => 'aceite'])));
        $this->assertStringContainsString($enAtencion->codigo, $html);
        $this->assertStringNotContainsString($abierto->codigo, $html);
    }

    public function test_el_operador_no_ve_reportes_qr_en_la_bandeja(): void
    {
        $ticket = $this->ticket('Tablero sin energía');
        $reporte = $this->reporte($this->activo, 'La planta hace un ruido extraño');
        $html = $this->codigos('todos', $this->operador);
        $this->assertStringContainsString($ticket->codigo, $html);
        $this->assertStringNotContainsString($reporte->codigo, $html);
        $this->assertStringNotContainsString('Reportados por QR', $html);
        $this->actingAs($this->operador)->get(route('tickets.index', ['bandeja' => 'qr']))->assertForbidden();
        $this->actingAs($this->operador)->get(route('tickets.index', ['bandeja' => 'otro']))->assertSessionHasErrors('bandeja');
        auth()->logout();
        $this->get(route('tickets.index', ['bandeja' => 'todos']))->assertRedirect(route('login'));
    }
}
