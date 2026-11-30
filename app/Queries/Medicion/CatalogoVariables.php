<?php

namespace App\Queries\Medicion;

use App\Enums\TipoVariableMedicion;
use App\Models\VariableMedicion;
use Illuminate\Support\Collection;

/** Catálogo de variables de medición, leído una vez por petición (servicio con alcance de petición). */
class CatalogoVariables
{
    /** @var Collection<string, VariableMedicion>|null */
    private ?Collection $variables = null;

    public function porCodigo(string $codigo): ?VariableMedicion
    {
        return $this->todas()->get($codigo);
    }

    /** @return Collection<string, VariableMedicion> variables de uso acumulado activas (seleccionables en periodicidades). */
    public function usoActivas(): Collection
    {
        return $this->todas()->filter(fn (VariableMedicion $v) => $v->activo && $v->tipo === TipoVariableMedicion::UsoAcumulado);
    }

    /** @return list<string> */
    public function codigosUsoActivos(): array
    {
        return $this->usoActivas()->keys()->all();
    }

    public function olvidar(): void
    {
        $this->variables = null;
    }

    /** @return Collection<string, VariableMedicion> */
    private function todas(): Collection
    {
        return $this->variables ??= VariableMedicion::query()->orderBy('nombre')->get()->keyBy('codigo');
    }
}
