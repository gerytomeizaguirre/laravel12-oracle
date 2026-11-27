<?php

namespace App\Http\Controllers\Calendario;

use App\Http\Controllers\Controller;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Queries\Calendario\CalendarioInstitucional;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * M11.2: calendario institucional de solo lectura (sin crear, mover ni aprobar). El alcance lo aplica la consulta con los
 * scopes visiblePara; aquí solo se validan parámetros y se calcula el período visible. No se fija zona horaria: las fechas
 * civiles no se convierten y las reservas se presentan en la zona de presentación existente (Operacion::ZONA).
 */
class CalendarioController extends Controller
{
    public const VISTAS = ['mes' => 'Mes', 'semana' => 'Semana', 'agenda' => 'Agenda'];

    public function index(Request $request, CalendarioInstitucional $calendario): View
    {
        $actor = $request->user();
        $datos = $this->validar($request);
        $vista = $datos['vista'] ?? 'mes';
        $fecha = CarbonImmutable::createFromFormat('!Y-m-d', $datos['fecha'] ?? Operacion::hoy());
        $categorias = array_values(array_unique($datos['tipos'] ?? []));

        $area = isset($datos['area']) ? Area::query()->visiblePara($actor)->find($datos['area']) : null;
        $proceso = isset($datos['proceso']) ? Proceso::query()->visiblePara($actor)->find($datos['proceso']) : null;
        if ((isset($datos['area']) && ! $area) || (isset($datos['proceso']) && ! $proceso)
            || ($area && $proceso && (int) $proceso->area_id !== $area->id)) {
            $this->rechazar('filtros', 'El área o proceso no está disponible para tu cuenta.');
        }
        $estado = $datos['estado'] ?? null;
        if ($estado !== null) {
            $enum = count($categorias) === 1 ? (CalendarioInstitucional::ESTADOS_FILTRABLES[$categorias[0]] ?? null) : null;
            if ($enum === null || $enum::tryFrom($estado) === null) {
                $this->rechazar('estado', 'El filtro de estado solo se aplica a un único tipo de evento con estados propios (órdenes, actividades o reservas).');
            }
        }

        [$desde, $hasta, $anterior, $siguiente] = match ($vista) {
            'semana' => [$fecha->startOfWeek(CarbonImmutable::MONDAY), $fecha->startOfWeek(CarbonImmutable::MONDAY)->addDays(6), $fecha->subWeek(), $fecha->addWeek()],
            'agenda' => $this->periodoAgenda($fecha, $datos['hasta'] ?? null),
            default => [$fecha->startOfMonth()->startOfWeek(CarbonImmutable::MONDAY), $fecha->endOfMonth()->endOfWeek(CarbonImmutable::SUNDAY)->startOfDay(),
                $fecha->startOfMonth()->subMonth(), $fecha->startOfMonth()->addMonth()],
        };

        $eventos = $calendario->consultar($actor, $desde, $hasta, $categorias, $area?->id, $proceso?->id, $estado);
        $porDia = [];
        foreach ($eventos as $evento) {
            // Un intervalo de varios días aparece en cada día que ocupa dentro del período visible.
            $dia = max($evento['dia_inicio'], $desde->toDateString());
            $ultimo = min($evento['dia_fin'], $hasta->toDateString());
            for ($d = CarbonImmutable::createFromFormat('!Y-m-d', $dia); $d->toDateString() <= $ultimo; $d = $d->addDay()) {
                $porDia[$d->toDateString()][] = $evento;
            }
        }
        $seleccionado = isset($datos['evento']) ? collect($eventos)->firstWhere('id', $datos['evento']) : null;

        $filtros = array_filter(['tipos' => $categorias ?: null, 'area' => $area?->id, 'proceso' => $proceso?->id, 'estado' => $estado],
            fn ($v) => $v !== null);
        $dias = (int) $desde->diffInDays($hasta);
        // Enlaces de navegación: conservan vista y filtros; en la agenda también la duración del período.
        $enlace = fn (CarbonImmutable $f, array $extra = []) => route('calendario', [...$filtros, 'vista' => $vista, 'fecha' => $f->toDateString(),
            ...($vista === 'agenda' ? ['hasta' => $f->addDays($dias)->toDateString()] : []), ...$extra]);

        return view('calendario.index', [
            'vista' => $vista,
            'fecha' => $fecha,
            'desde' => $desde,
            'hasta' => $hasta,
            'enlaces' => ['anterior' => $enlace($anterior), 'siguiente' => $enlace($siguiente),
                'hoy' => $enlace(CarbonImmutable::createFromFormat('!Y-m-d', Operacion::hoy()))],
            'enlace' => $enlace,
            'hoy' => Operacion::hoy(),
            'eventos' => $eventos,
            'porDia' => $porDia,
            'seleccionado' => $seleccionado,
            'eventoSolicitado' => $datos['evento'] ?? null,
            'filtros' => $filtros,
            'categorias' => $categorias,
            'areas' => Area::query()->visiblePara($actor)->orderBy('nombre')->get(['id', 'nombre']),
            'procesos' => Proceso::query()->visiblePara($actor)->when($area, fn ($q) => $q->where('area_id', $area->id))
                ->orderBy('nombre')->get(['id', 'area_id', 'nombre']),
            'area' => $area,
            'proceso' => $proceso,
            'estado' => $estado,
        ]);
    }

    private function validar(Request $request): array
    {
        $validador = Validator::make($request->query(), [
            'vista' => ['nullable', Rule::in(array_keys(self::VISTAS))],
            'fecha' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2099-12-31'],
            'hasta' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2099-12-31'],
            'tipos' => ['nullable', 'array', 'max:'.count(CalendarioInstitucional::CATEGORIAS)],
            'tipos.*' => ['string', Rule::in(array_keys(CalendarioInstitucional::CATEGORIAS))],
            'area' => ['nullable', 'integer', 'min:1'],
            'proceso' => ['nullable', 'integer', 'min:1'],
            'estado' => ['nullable', 'string', 'max:30'],
            'evento' => ['nullable', 'string', 'max:120', 'regex:/^[a-z]+-\d+-[a-z]+-\d{4}-\d{2}-\d{2}$/'],
        ], [
            'fecha.*' => 'Indica una fecha válida (AAAA-MM-DD) entre 2000 y 2099.',
            'hasta.*' => 'Indica una fecha final válida (AAAA-MM-DD) entre 2000 y 2099.',
            'tipos.*' => 'Selecciona tipos de evento de la lista.',
            'tipos.*.*' => 'Selecciona tipos de evento de la lista.',
            'vista.*' => 'Elige la vista de mes, semana o agenda.',
            'evento.*' => 'El evento seleccionado no es válido.',
        ]);
        if ($validador->fails()) {
            throw ValidationException::withMessages(['filtros' => $validador->errors()->first()])->redirectTo(route('calendario'));
        }

        return $validador->validated();
    }

    /** Agenda: desde la fecha hasta la fecha final (por omisión, 14 días), como máximo MAX_DIAS días. */
    private function periodoAgenda(CarbonImmutable $fecha, ?string $hasta): array
    {
        $fin = $hasta === null ? $fecha->addDays(13) : CarbonImmutable::createFromFormat('!Y-m-d', $hasta);
        if ($fin->lt($fecha)) {
            $this->rechazar('filtros', 'La fecha final no puede ser anterior a la inicial.');
        }
        $dias = (int) $fecha->diffInDays($fin) + 1;
        if ($dias > CalendarioInstitucional::MAX_DIAS) {
            $this->rechazar('filtros', 'El período consultado no puede superar '.CalendarioInstitucional::MAX_DIAS.' días.');
        }

        return [$fecha, $fin, $fecha->subDays($dias), $fecha->addDays($dias)];
    }

    private function rechazar(string $campo, string $mensaje): never
    {
        throw ValidationException::withMessages([$campo => $mensaje])->redirectTo(route('calendario'));
    }
}
