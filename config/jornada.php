<?php

// Plan v4 (C-7/C-8): jornada laboral para el sueldo del período, la utilización y las horas extra. Sin variables de
// entorno: se ajusta aquí. Días ISO (1 = lunes … 7 = domingo). Feriados y permisos quedan para una etapa posterior.
return [
    'horas_diarias' => 8,
    'dias_laborales' => [1, 2, 3, 4, 5],
    // Horas extra: recargo sobre la tarifa por hora y máximo diario que se paga como extra.
    'factor_extra' => 1.5,
    'maximo_extra_diario' => 2,
];
