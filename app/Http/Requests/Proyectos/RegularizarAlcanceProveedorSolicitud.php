<?php

namespace App\Http\Requests\Proyectos;

use App\Models\Proveedor;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * B-31 (opción B): solo área, proceso, versión leída y motivo. Cualquier otro dato (tipo, estado, homologación, datos
 * de contacto, documentos, contratos…) se rechaza: el acto administrativo no cambia nada más del proveedor.
 */
class RegularizarAlcanceProveedorSolicitud extends FormRequest
{
    private const PERMITIDOS = ['_token', '_method', 'area_id', 'proceso_id', 'version', 'motivo'];

    public function authorize(): bool
    {
        $proveedor = $this->route('proveedor');

        // La acción decide entre regularizar, repetir sin cambios (idempotencia) o rechazar un proveedor ya regularizado.
        return $proveedor instanceof Proveedor && ($this->user()?->tienePermiso('proveedores.regularizar') ?? false);
    }

    public function rules(): array
    {
        return [
            'area_id' => ['required', 'integer', 'min:1'],
            'proceso_id' => ['required', 'integer', 'min:1'],
            'version' => ['required', 'integer', 'min:1'],
            'motivo' => ['required', 'string', 'min:10', 'max:1000'],
            'tipo' => ['prohibited'],
            'estado' => ['prohibited'],
            'activo' => ['prohibited'],
            'homologacion' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            'motivo.required' => 'Indica el motivo de la regularización (de 10 a 1000 caracteres).',
            'motivo.min' => 'El motivo debe tener al menos 10 caracteres.',
            'tipo.prohibited' => 'El tipo de proveedor lo determina el Gestor contractual del alcance, no este acto administrativo.',
            'estado.prohibited' => 'Este acto no cambia el estado del proveedor.',
            'activo.prohibited' => 'Este acto no cambia el estado del proveedor.',
            'homologacion.prohibited' => 'Este acto no homologa al proveedor.',
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach (array_diff(array_keys($this->all()), self::PERMITIDOS) as $campo) {
                if (! $validator->errors()->has($campo)) {
                    $validator->errors()->add($campo, 'Este dato no forma parte de la regularización de alcance.');
                }
            }
        }];
    }

    /** @return array{area_id: int, proceso_id: int, version: int, motivo: string} */
    public function datos(): array
    {
        $v = $this->validated();

        return ['area_id' => (int) $v['area_id'], 'proceso_id' => (int) $v['proceso_id'], 'version' => (int) $v['version'], 'motivo' => trim($v['motivo'])];
    }
}
