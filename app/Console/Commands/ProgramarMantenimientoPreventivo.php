<?php

namespace App\Console\Commands;

use App\Actions\Mantenimiento\ProgramarMantenimiento;
use Illuminate\Console\Command;

/**
 * M6.2: genera las órdenes preventivas pendientes. Idempotente: puede ejecutarse varias veces o en paralelo sin
 * duplicar órdenes. No concede autorizaciones: las órdenes nacen en borrador.
 */
class ProgramarMantenimientoPreventivo extends Command
{
    protected $signature = 'sigo:programar-mantenimiento
        {--plan=* : Procesar solo estos planes (ID)}';

    protected $description = 'Genera las órdenes de mantenimiento preventivo pendientes (idempotente; órdenes en borrador).';

    public function handle(ProgramarMantenimiento $programar): int
    {
        $planes = array_values(array_filter(array_map('intval', (array) $this->option('plan')), fn (int $id) => $id > 0));
        $resumen = $programar->ejecutar(null, $planes, 'programador');

        $this->info("Programación preventiva del {$resumen['hoy']} (ventana hasta {$resumen['hasta']}). Lote {$resumen['lote']}.");
        $this->table(['Planes examinados', 'Ocurrencias generadas', 'Ya existentes', 'Bloqueadas', 'Vencidas (revisión)', 'Errores controlados'],
            [[$resumen['examinados'], $resumen['generadas'], $resumen['existentes'], $resumen['bloqueados'], $resumen['vencidas'], $resumen['errores']]]);

        return $resumen['errores'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
