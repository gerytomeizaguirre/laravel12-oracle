<?php

// Servicio predictivo local (Python, solo biblioteca estándar). Si el intérprete no existe o no responde a tiempo, la
// aplicación muestra «servicio no disponible» y sigue funcionando. Sin variables de entorno: se ajusta aquí.
return [
    'python' => is_file('C:\\Python314\\python.exe') ? 'C:\\Python314\\python.exe' : 'python3',
    'script' => base_path('scripts/prediccion/prediccion_mantenimiento.py'),
    'timeout' => 5,
];
