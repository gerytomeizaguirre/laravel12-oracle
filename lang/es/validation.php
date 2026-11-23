<?php

return [
    'required' => 'El campo :attribute es obligatorio.',
    'string' => 'El campo :attribute debe ser texto.',
    'email' => 'Ingresa un correo electrónico válido.',
    'max' => ['string' => 'El campo :attribute no debe superar :max caracteres.'],
    'min' => ['string' => 'El campo :attribute debe tener al menos :min caracteres.'],
    'confirmed' => 'La confirmación de :attribute no coincide.',
    'current_password' => 'La contraseña actual no es correcta.',
    'unique' => 'El valor de :attribute ya está registrado.',
    'boolean' => 'El campo :attribute no es válido.',
    'regex' => 'El formato de :attribute no es válido.',
    'different' => 'El campo :attribute debe ser diferente de :other.',
    'prohibited' => 'No está permitido modificar :attribute desde este formulario.',
    'password' => [
        'letters' => 'La contraseña debe contener letras.',
        'mixed' => 'La contraseña debe contener mayúsculas y minúsculas.',
        'numbers' => 'La contraseña debe contener al menos un número.',
        'symbols' => 'La contraseña debe contener al menos un símbolo.',
    ],
    'attributes' => [
        'name' => 'nombre completo', 'email' => 'correo electrónico',
        'password' => 'contraseña', 'current_password' => 'contraseña actual',
        'telefono' => 'teléfono', 'cargo' => 'cargo', 'rol' => 'rol',
        'activo' => 'estado de la cuenta', 'area_id' => 'área',
        'remember' => 'recordar sesión', 'token' => 'enlace de recuperación',
    ],
];
