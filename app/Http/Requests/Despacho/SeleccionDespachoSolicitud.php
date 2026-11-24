<?php

namespace App\Http\Requests\Despacho;

use App\Models\Proceso;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Forma de la selección de un paso del despacho. La pertenencia al alcance y la coherencia del contexto
 * se comprueban en ContextoDespacho contra la base de datos; aquí solo se acepta el campo del paso.
 */
class SeleccionDespachoSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Proceso::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        // El formulario usa un único grupo de opciones («plantilla-ID» o «descripcion») para que funcione sin
        // JavaScript; si se elige una plantilla, el texto escrito en la descripción no se envía al validador.
        $seleccion = $this->input('seleccion');
        if (is_string($seleccion) && preg_match('/^plantilla-(\d{1,10})$/', $seleccion, $m)) {
            $this->replace(['modo' => 'plantilla', 'plantilla_id' => $m[1]] + $this->except(['seleccion', 'descripcion', 'modo', 'plantilla_id']));
        } elseif ($seleccion === 'descripcion') {
            $this->replace(['modo' => 'descripcion'] + $this->except(['seleccion', 'modo', 'plantilla_id']));
        } elseif ($seleccion !== null) {
            $this->replace(['modo' => 'invalido'] + $this->except(['seleccion', 'modo']));
        }
        if (is_string($this->input('descripcion'))) {
            $this->merge(['descripcion' => trim($this->input('descripcion'))]);
        }
    }

    /** Ante un error se vuelve al paso enviado, no a la última página visitada (p. ej., en otra pestaña). */
    protected function getRedirectUrl(): string
    {
        return self::urlDelPaso($this->input('paso'));
    }

    public static function urlDelPaso(mixed $paso): string
    {
        return in_array($paso, ['proceso', 'subarea', 'activo', 'actividad'], true)
            ? route('despacho', ['paso' => $paso]) : route('despacho');
    }

    public function rules(): array
    {
        $solo = fn (string $paso) => ['prohibited_unless:paso,'.$paso];

        return [
            'paso' => ['required', 'in:proceso,subarea,activo,actividad'],
            'proceso_id' => ['required_if:paso,proceso', ...$solo('proceso'), 'integer', 'min:1'],
            'subarea_id' => ['required_if:paso,subarea', ...$solo('subarea'), 'integer', 'min:0'],
            'activo_id' => ['required_if:paso,activo', ...$solo('activo'), 'integer', 'min:0'],
            'modo' => ['required_if:paso,actividad', ...$solo('actividad'), 'in:plantilla,descripcion'],
            'plantilla_id' => ['required_if:modo,plantilla', 'prohibited_unless:modo,plantilla', 'integer', 'min:1'],
            'descripcion' => ['required_if:modo,descripcion', 'prohibited_unless:modo,descripcion', 'string', 'min:5', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            'proceso_id.required_if' => 'Selecciona un proceso.',
            'subarea_id.required_if' => 'Selecciona una subárea o elige trabajar directamente sobre el proceso.',
            'activo_id.required_if' => 'Selecciona un activo o continúa sin activo.',
            'modo.required_if' => 'Elige una actividad del catálogo o describe el trabajo.',
            'plantilla_id.required_if' => 'Selecciona una actividad del catálogo.',
            'descripcion.required_if' => 'Describe brevemente la actividad o el proyecto.',
            'descripcion.min' => 'La descripción debe tener al menos 5 caracteres.',
            'descripcion.max' => 'La descripción admite hasta 500 caracteres.',
            '*.prohibited_unless' => 'Este dato no corresponde al paso enviado.',
        ];
    }
}
