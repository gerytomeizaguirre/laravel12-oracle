<span @class(['inline-flex rounded-full px-3 py-1 text-xs font-semibold', 'bg-teal-50 text-teal-800' => $ficha->activo, 'bg-slate-100 text-slate-700' => ! $ficha->activo])>
    {{ ($femenino ?? false) ? ($ficha->activo ? 'Activa' : 'Inactiva') : ($ficha->activo ? 'Activo' : 'Inactivo') }}
</span>
