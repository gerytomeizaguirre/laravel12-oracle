<?php

namespace App\Http\Requests\Recursos;

use App\Enums\CategoriaRecurso;
use App\Enums\EstadoRecurso;
use App\Enums\TipoRecurso;
use App\Models\Operacion;
use App\Models\Recurso;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListarRecursosSolicitud extends FormRequest
{
    public const ORDENES = ['codigo', 'nombre', 'recientes'];

    protected $redirectRoute = 'recursos.index';

    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Recurso::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->query('q'))) {
            $this->merge(['q' => trim($this->query('q'))]);
        }
    }

    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'categoria' => ['nullable', 'string', Rule::in(CategoriaRecurso::valores())],
            'tipo' => ['nullable', 'string', Rule::in(TipoRecurso::valores())],
            'estado' => ['nullable', 'string', Rule::in(EstadoRecurso::valores())],
            // IDs fuera del alcance no producen resultados: la consulta siempre aplica visiblePara.
            'area' => ['nullable', 'integer', 'min:1'],
            'proceso' => ['nullable', 'integer', 'min:1'],
            // Consulta de disponibilidad por período [desde, hasta), en hora local.
            'desde' => ['nullable', 'required_with:hasta', 'date_format:'.GuardarReservaSolicitud::FORMATO],
            'hasta' => ['nullable', 'required_with:desde', 'date_format:'.GuardarReservaSolicitud::FORMATO, 'after:desde'],
            'orden' => ['nullable', 'string', Rule::in(self::ORDENES)],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return ['hasta.after' => 'El fin del período debe ser posterior al inicio.'];
    }

    /** @return array{q: ?string, categoria: ?string, tipo: ?string, estado: ?string, area: ?int, proceso: ?int, desde: ?CarbonImmutable, hasta: ?CarbonImmutable, orden: string} */
    public function filtros(): array
    {
        $instante = fn (string $campo) => $this->validated($campo) === null ? null
            : CarbonImmutable::createFromFormat('!'.GuardarReservaSolicitud::FORMATO, $this->validated($campo), Operacion::ZONA)->utc();

        return [
            'q' => $this->validated('q') ?: null,
            'categoria' => $this->validated('categoria'),
            'tipo' => $this->validated('tipo'),
            'estado' => $this->validated('estado'),
            'area' => $this->validated('area') === null ? null : (int) $this->validated('area'),
            'proceso' => $this->validated('proceso') === null ? null : (int) $this->validated('proceso'),
            'desde' => $instante('desde'),
            'hasta' => $instante('hasta'),
            'orden' => $this->validated('orden') ?? 'codigo',
        ];
    }
}
