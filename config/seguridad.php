<?php

/*
| Verificación en 2 pasos (docs/VERIFICACION_DOS_PASOS.md), D-35 provisional. Valores fijos, sin variables de entorno.
| `obligatoria_para`: roles (valores de App\Enums\Rol) que deben activarla antes de usar SIGO. Vacío: es voluntaria
| para todos, hasta que la institución decida a quién exigirla.
*/
return [
    'dos_pasos' => [
        'obligatoria_para' => [],
        'emisor' => 'SIGO',
        'minutos_desafio' => 5,
    ],
];
