<?php

namespace App\Http\Requests\Proyectos;

use App\Enums\ModalidadProyecto;
use App\Models\Proyecto;
use Illuminate\Validation\Rule;

/** M8.1: reglas y mensajes compartidos por el alta y la edición de proyectos. */
final class ReglasProyecto
{
    /** @return array<string, list<mixed>> */
    public static function contenido(): array
    {
        return [
            'nombre' => ['required', 'string', 'min:3', 'max:150'],
            'objetivo' => ['required', 'string', 'min:10', 'max:2000'],
            'alcance' => ['required', 'string', 'min:10', 'max:5000'],
            'modalidad' => ['required', 'string', Rule::enum(ModalidadProyecto::class)],
            'coordinador_id' => ['nullable', 'integer', 'min:1'],
            // Fase 2: opcional en borrador (se exige al planificar o iniciar); si se escribe, debe ser una explicación real.
            'justificacion_mixta' => ['exclude_unless:modalidad,mixta', 'nullable', 'string', 'min:'.Proyecto::MINIMO_JUSTIFICACION, 'max:3000'],
            'fecha_inicio' => ['required', 'date_format:Y-m-d'],
            'fecha_limite' => ['required', 'date_format:Y-m-d', 'after_or_equal:fecha_inicio'],
        ];
    }

    /** Datos de control que fija el servidor: nunca se aceptan del formulario. */
    public static function controlServidor(): array
    {
        return array_fill_keys(['codigo', 'operacion_id', 'estado', 'area_id', 'creado_por_id', 'registrada_por_id'], ['prohibited']);
    }

    public static function mensajes(): array
    {
        return [
            'nombre.required' => 'Indica el nombre del proyecto.',
            'nombre.min' => 'El nombre debe tener al menos 3 caracteres.',
            'nombre.max' => 'El nombre no puede superar 150 caracteres.',
            'objetivo.required' => 'Describe el objetivo del proyecto.',
            'objetivo.min' => 'Describe el objetivo con al menos 10 caracteres.',
            'objetivo.max' => 'El objetivo no puede superar 2000 caracteres.',
            'alcance.required' => 'Describe el alcance del proyecto.',
            'alcance.min' => 'Describe el alcance con al menos 10 caracteres.',
            'alcance.max' => 'El alcance no puede superar 5000 caracteres.',
            'modalidad.required' => 'Selecciona la modalidad de ejecución.',
            'modalidad.enum' => 'La modalidad debe ser interna, externa o mixta.',
            'justificacion_mixta.min' => 'Explica la ejecución mixta con al menos '.Proyecto::MINIMO_JUSTIFICACION.' caracteres: qué hará el personal de la organización y qué el proveedor externo.',
            'justificacion_mixta.max' => 'La justificación no puede superar 3000 caracteres.',
            'fecha_inicio.required' => 'Indica la fecha de inicio prevista.',
            'fecha_inicio.date_format' => 'La fecha de inicio debe ser una fecha válida.',
            'fecha_limite.required' => 'Indica la fecha de finalización prevista.',
            'fecha_limite.date_format' => 'La fecha de finalización debe ser una fecha válida.',
            'fecha_limite.after_or_equal' => 'La fecha de finalización debe ser igual o posterior a la de inicio.',
            'codigo.prohibited' => 'El código del proyecto lo asigna el sistema y no puede modificarse.',
            'operacion_id.prohibited' => 'La orden central la crea el sistema con el proyecto.',
            'estado.prohibited' => 'El estado se gestiona en la orden central, no en el formulario del proyecto.',
            'area_id.prohibited' => 'El área responsable es la del proceso; no se elige en este formulario.',
            'creado_por_id.prohibited' => 'El autor del proyecto es la cuenta que lo registra.',
            'registrada_por_id.prohibited' => 'El autor de cada versión es la cuenta que la guarda.',
        ];
    }

    public static function atributos(): array
    {
        return ['nombre' => 'nombre', 'objetivo' => 'objetivo', 'alcance' => 'alcance', 'modalidad' => 'modalidad',
            'coordinador_id' => 'coordinador', 'justificacion_mixta' => 'justificación de la ejecución mixta', 'fecha_inicio' => 'fecha de inicio', 'fecha_limite' => 'fecha de finalización'];
    }
}
