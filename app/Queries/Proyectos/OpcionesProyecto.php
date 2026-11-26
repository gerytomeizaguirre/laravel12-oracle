<?php

namespace App\Queries\Proyectos;

use App\Models\User;
use App\Queries\Mantenimiento\OpcionesCorrectivo;
use Illuminate\Support\Collection;

/**
 * M8.1: opciones del formulario de proyecto. Reutiliza las de órdenes con área gestionada (M6.4/M5.2): procesos activos
 * con asignación explícita y área a cargo, subáreas activas, activos habilitados y supervisores aptos por proceso. Los
 * coordinadores posibles son supervisores y operadores aptos (mismas reglas que ValidarCoordinadorProyecto).
 * Es una ayuda visual: CrearProyecto y ActualizarProyecto revalidan todo en el servidor.
 */
class OpcionesProyecto
{
    public function __construct(private OpcionesCorrectivo $opciones) {}

    /** @return array<string, Collection> */
    public function para(User $actor): array
    {
        $o = $this->opciones->para($actor);
        $coordinadores = $o['supervisores']->map(fn ($u) => (object) ((array) $u + ['rol' => 'Supervisor']))
            ->concat($o['ejecutores']->map(fn ($u) => (object) ((array) $u + ['rol' => 'Operador'])))
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();

        return ['procesos' => $o['procesos'], 'subareas' => $o['subareas'], 'activos' => $o['activos'],
            'supervisores' => $o['supervisores'], 'coordinadores' => $coordinadores];
    }
}
