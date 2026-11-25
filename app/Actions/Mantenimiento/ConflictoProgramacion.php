<?php

namespace App\Actions\Mantenimiento;

use RuntimeException;

/** M6.2: otra ejecución resolvió la ocurrencia o avanzó el plan entre la lectura y la escritura condicional. */
final class ConflictoProgramacion extends RuntimeException {}
