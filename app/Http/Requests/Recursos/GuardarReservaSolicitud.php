<?php

namespace App\Http\Requests\Recursos;

use App\Models\Operacion;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Nueva reserva desde el detalle del recurso (pantalla 18). Las fechas llegan en hora local
 * (America/Tegucigalpa) y se convierten a UTC. Disponibilidad, vínculos y período se deciden en
 * CrearReserva con las filas bloqueadas; esta validación solo da forma a los datos.
 */
class GuardarReservaSolicitud extends FormRequest
{
    public const FORMATO = 'Y-m-d\TH:i';

    protected $errorBag = 'reserva';

    public function authorize(): bool
    {
        return $this->user()?->can('reservar', $this->route('recurso')) ?? false;
    }

    public function rules(): array
    {
        return [
            'operacion_id' => ['required', 'integer', Rule::exists('operaciones', 'id')],
            'actividad_id' => ['nullable', 'integer', Rule::exists('actividades', 'id')],
            'cantidad' => ['required', 'integer', 'min:1', 'max:'.GuardarRecursoSolicitud::CANTIDAD_MAXIMA],
            'inicio' => ['required', 'date_format:'.self::FORMATO],
            'fin' => ['required', 'date_format:'.self::FORMATO, 'after:inicio'],
            'token_envio' => ['required', 'uuid'],
            'version_recurso' => ['nullable', 'integer', 'min:1'],
            'huella_envio' => ['prohibited'],
            // El recurso viene de la ruta y el autor de la sesión; el estado lo fija el ciclo de vida.
            'recurso_id' => ['prohibited'],
            'estado' => ['prohibited'],
            'creado_por_id' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            'operacion_id.exists' => 'Selecciona una operación válida.',
            'actividad_id.exists' => 'Selecciona una actividad válida.',
            'fin.after' => 'El fin debe ser posterior al inicio: los períodos son [inicio, fin).',
            'estado.prohibited' => 'El estado se cambia con las acciones de la reserva, no desde este formulario.',
            // M9.2: campos ocultos del formulario; un valor ausente o alterado se explica sin nombres técnicos.
            'token_envio.*' => 'El formulario de reserva no es válido o expiró. Actualiza la página.',
            'version_recurso.*' => 'El formulario de reserva no es válido o está desactualizado. Actualiza la página.',
        ];
    }

    /** @return array{operacion_id: int, actividad_id: ?int, cantidad: int, inicio: CarbonImmutable, fin: CarbonImmutable, token_envio?: string, version_recurso?: int} */
    public function datos(): array
    {
        $instante = fn (string $campo) => CarbonImmutable::createFromFormat('!'.self::FORMATO, $this->validated($campo), Operacion::ZONA)->utc();

        return [
            'operacion_id' => (int) $this->validated('operacion_id'),
            'actividad_id' => $this->validated('actividad_id') === null ? null : (int) $this->validated('actividad_id'),
            'cantidad' => (int) $this->validated('cantidad'),
            'inicio' => $instante('inicio'),
            'fin' => $instante('fin'),
        ] + array_filter([
            'token_envio' => $this->validated('token_envio'),
            'version_recurso' => $this->validated('version_recurso'),
        ], fn ($valor) => $valor !== null);
    }
}
