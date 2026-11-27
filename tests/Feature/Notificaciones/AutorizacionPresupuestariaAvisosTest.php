<?php

namespace Tests\Feature\Notificaciones;

use App\Actions\Presupuestos\PresentarPresupuesto;
use App\Models\SolicitudAutorizacion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Feature\Presupuestos\ContextoPresupuestos;
use Tests\TestCase;

/** La autorización económica M10.1 avisa solo a quienes pueden decidirla según M5.3. */
class AutorizacionPresupuestariaAvisosTest extends TestCase
{
    use ContextoPresupuestos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
    }

    public function test_presentacion_real_notifica_solo_al_aprobador_vigente_y_reenvio_no_duplica(): void
    {
        $sinFacultad = User::factory()->rol('supervisor')->create();
        $this->area->supervisores()->attach($sinFacultad->id);
        $this->procesoOrden->usuarios()->attach($sinFacultad, ['activo' => true]);
        $this->actingAs($this->admin)->post(route('areas.aprobadores.store', $this->otraArea),
            ['user_id' => $this->otroSupervisor->id])->assertSessionHasNoErrors();
        $inactivo = User::factory()->rol('supervisor')->create();
        $this->area->supervisores()->attach($inactivo->id);
        $this->procesoOrden->usuarios()->attach($inactivo, ['activo' => true]);
        $this->actingAs($this->admin)->post(route('areas.aprobadores.store', $this->area),
            ['user_id' => $inactivo->id])->assertSessionHasNoErrors();
        $inactivo->forceFill(['activo' => false])->save();

        $this->crear()->assertSessionHasNoErrors();
        $this->partida(['precio_unitario' => '800'])->assertSessionHasNoErrors();
        $solicitud = app(PresentarPresupuesto::class)->ejecutar($this->laura, $this->operacion, $this->vigente()->id,
            'Comentario reservado del presupuesto');

        $avisos = DatabaseNotification::query()->where('type', 'autorizacion.solicitada')->get();
        $this->assertSame([$this->sofia->id], $avisos->pluck('notifiable_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(['operacion', $this->operacion->id], [$avisos->sole()->data['entidad_tipo'], $avisos->sole()->data['entidad_id']]);
        foreach ([$this->laura, $sinFacultad, $this->otroSupervisor, $inactivo] as $noDestinatario) {
            $this->assertFalse($avisos->contains('notifiable_id', $noDestinatario->id));
        }
        $contenido = $avisos->sole()->toJson(JSON_UNESCAPED_UNICODE);
        foreach (['800.00', 'Comentario reservado', '/storage/', 'private/', 'importe'] as $secreto) {
            $this->assertStringNotContainsString($secreto, $contenido);
        }

        $this->presentar(null, $this->vigente()->id)->assertSessionHasNoErrors();
        $this->assertSame(1, SolicitudAutorizacion::query()->whereKey($solicitud->id)->count());
        $this->assertSame(1, DatabaseNotification::query()->where('type', 'autorizacion.solicitada')->count());
    }

    public function test_rollback_de_presentacion_no_conserva_solicitud_ni_aviso(): void
    {
        $this->crear()->assertSessionHasNoErrors();
        $this->partida(['precio_unitario' => '800'])->assertSessionHasNoErrors();

        try {
            DB::transaction(function (): void {
                app(PresentarPresupuesto::class)->ejecutar($this->laura, $this->operacion, $this->vigente()->id, null);
                throw new RuntimeException('Revertir la transacción exterior');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(0, SolicitudAutorizacion::query()->where('tipo', 'presupuestaria')->count());
        $this->assertSame(0, DatabaseNotification::query()->where('type', 'autorizacion.solicitada')->count());
        $this->assertSame('borrador', $this->vigente()->estado->value);
    }
}
