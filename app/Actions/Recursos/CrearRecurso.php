<?php

namespace App\Actions\Recursos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\CategoriaRecurso;
use App\Enums\TipoRecurso;
use App\Models\Recurso;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class CrearRecurso
{
    public const CON_VALORES = ['codigo', 'categoria', 'tipo', 'cantidad_total', 'estado', 'area_id'];

    public function __construct(
        private RegistrarAuditoria $auditoria,
        private ValidarAreaRecurso $areas,
    ) {}

    /** @param  array{nombre: string, categoria: string, tipo: string, marca_modelo: ?string, numero_serie: ?string, cantidad_total: int, unidad: ?string, estado: string, area_id: int, ubicacion: ?string, descripcion: ?string}  $datos */
    public function ejecutar(User $actor, array $datos): Recurso
    {
        return DB::transaction(function () use ($actor, $datos) {
            Gate::forUser($actor)->authorize('create', Recurso::class);
            $this->areas->custodiable($actor, $datos['area_id']);

            $recurso = (new Recurso)->forceFill(self::normalizar($datos) + ['creado_por_id' => $actor->id]);
            $recurso->save();
            $recurso->forceFill(['codigo' => sprintf('%s-%05d', CategoriaRecurso::from($datos['categoria'])->prefijo(), $recurso->id)])->save();

            $valores = [];
            foreach (self::CON_VALORES as $campo) {
                $valores[$campo] = ['antes' => null, 'despues' => $recurso->getAttributes()[$campo]];
            }
            $this->auditoria->registrarRecurso('recurso.creado', $recurso, $actor, array_keys($recurso->getAttributes()), $valores);

            return $recurso;
        });
    }

    /** Un recurso individual es una sola unidad: cantidad 1 y sin unidad de medida. */
    public static function normalizar(array $datos): array
    {
        $individual = $datos['tipo'] === TipoRecurso::Individual->value;

        return [
            'nombre' => $datos['nombre'],
            'categoria' => $datos['categoria'],
            'tipo' => $datos['tipo'],
            'marca_modelo' => $datos['marca_modelo'],
            'numero_serie' => $datos['numero_serie'],
            'cantidad_total' => $individual ? 1 : $datos['cantidad_total'],
            'unidad' => $individual ? null : $datos['unidad'],
            'estado' => $datos['estado'],
            'area_id' => $datos['area_id'],
            'ubicacion' => $datos['ubicacion'],
            'descripcion' => $datos['descripcion'],
        ];
    }
}
