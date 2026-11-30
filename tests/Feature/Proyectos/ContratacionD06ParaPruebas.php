<?php

namespace Tests\Feature\Proyectos;

use App\Actions\Proyectos\GestionarDesignacionContractual;
use App\Actions\Proyectos\GestionContratos;
use App\Actions\Proyectos\GestionHomologaciones;
use App\Actions\Proyectos\GestionProveedores;
use App\Enums\EstadoContrato;
use App\Enums\FacultadContractual;
use App\Models\Area;
use App\Models\Contrato;
use App\Models\DesignacionContractual;
use App\Models\Proceso;
use App\Models\Proveedor;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/** Fixtures M8 con el circuito D-06 real; los tests de otros módulos conservan su foco. */
trait ContratacionD06ParaPruebas
{
    protected function designarContratoParaPrueba(User $admin, User $gestor, User $responsable, Area $area, Proceso $proceso): void
    {
        foreach ([[$gestor, FacultadContractual::Gestor], [$responsable, FacultadContractual::Responsable]] as [$usuario, $facultad]) {
            if (! $usuario->supervisaArea($area)) {
                $area->supervisores()->syncWithoutDetaching([$usuario->id]);
            }
            if (! $usuario->tieneProcesoAsignado($proceso->id)) {
                $proceso->usuarios()->syncWithoutDetaching([$usuario->id => ['activo' => true]]);
            }
            if (DesignacionContractual::query()->where('user_id', $usuario->id)->where('facultad', $facultad->value)
                ->where('area_id', $area->id)->where('proceso_id', $proceso->id)->where('activa', true)->exists()) {
                continue;
            }
            app(GestionarDesignacionContractual::class)->designar($admin, [
                'user_id' => $usuario->id, 'facultad' => $facultad->value,
                'area_id' => $area->id, 'proceso_id' => $proceso->id,
                'vigente_desde' => now()->format('Y-m-d H:i:s'),
                'vigente_hasta' => now()->addYear()->format('Y-m-d H:i:s'),
                'motivo' => 'Designación contractual para preservar regresión M8.',
            ]);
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

    protected function formalizarContratoParaPrueba(User $gestor, User $responsable, Contrato $contrato,
        string $fechaFormalizacion): Contrato
    {
        $this->actingAs($gestor)->post(route('contratos.documentos.store', $contrato), [
            'version' => $contrato->version, 'token_envio' => (string) Str::uuid(), 'tipo' => 'contrato',
            'archivo' => UploadedFile::fake()->create('contrato-firmado.pdf', 20, 'application/pdf'),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $documento = $contrato->documentos()->where('version_contrato', $contrato->version)->latest('id')->firstOrFail();
        app(GestionContratos::class)->cambiarEstado($responsable, $contrato, $contrato->version,
            EstadoContrato::Formalizado, 'Formalización independiente documentada', $fechaFormalizacion,
            $documento->id, 'Las firmas de ambas partes fueron verificadas.', true);

        return $contrato->fresh();
    }
}
