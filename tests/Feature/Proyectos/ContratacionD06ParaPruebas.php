<?php

namespace Tests\Feature\Proyectos;

use App\Actions\Proyectos\GestionHomologaciones;
use App\Actions\Proyectos\GestionProveedores;
use App\Models\Area;
use App\Models\Proceso;
use App\Models\Proveedor;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * Fixtures de proveedores de la versión reducida: las facultades contractuales nacen de supervisar el área y tener
 * asignado el proceso (FacultadesContractuales), sin designaciones ni contratos del módulo anterior.
 */
trait ContratacionD06ParaPruebas
{
    protected function designarContratoParaPrueba(User $admin, User $gestor, User $responsable, Area $area, Proceso $proceso): void
    {
        foreach ([$gestor, $responsable] as $usuario) {
            if (! $usuario->supervisaArea($area)) {
                $area->supervisores()->syncWithoutDetaching([$usuario->id]);
            }
            if (! $usuario->tieneProcesoAsignado($proceso->id)) {
                $proceso->usuarios()->syncWithoutDetaching([$usuario->id => ['activo' => true]]);
            }
        }
    }

    protected function proveedorContratacionParaPrueba(User $admin, User $gestor, User $responsable,
        Area $area, Proceso $proceso, string $razon): Proveedor
    {
        $this->designarContratoParaPrueba($admin, $gestor, $responsable, $area, $proceso);
        $proveedor = app(GestionProveedores::class)->crear($gestor, [
            'razon_social' => $razon, 'tipo' => 'empresa', 'area_id' => $area->id, 'proceso_id' => $proceso->id,
            'contacto_comercial' => 'Oficina comercial', 'correo' => 'contacto@ejemplo.test',
            'telefono' => '2222-2222', 'token_envio' => (string) Str::uuid(),
        ]);
        $this->actingAs($gestor)->post(route('proveedores.documentos.store', $proveedor), [
            'version' => $proveedor->version, 'token_envio' => (string) Str::uuid(),
            'tipo' => 'Documento registral de prueba',
            'archivo' => UploadedFile::fake()->create('registro.pdf', 20, 'application/pdf'),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $solicitud = app(GestionHomologaciones::class)->solicitar($gestor, $proveedor, [
            'version' => $proveedor->version, 'token_envio' => (string) Str::uuid(),
            'procesos' => [$proceso->id], 'motivo' => 'Homologación expresa para este proceso.',
        ]);
        app(GestionHomologaciones::class)->decidir($responsable, $solicitud, [
            'resultado' => 'aprobada', 'motivo' => 'Documento registral revisado para el proceso.',
        ]);

        return $proveedor;
    }
}
