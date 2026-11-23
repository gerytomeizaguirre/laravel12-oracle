@props(['title'])
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="referrer" content="no-referrer">
    <title>{{ $title }} · SIGO</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-slate-50 text-slate-900 antialiased">
    <a href="#contenido" class="sr-only focus:not-sr-only focus:fixed focus:left-4 focus:top-4 focus:z-50 focus:bg-white focus:p-3">Ir al contenido</a>
    <main id="contenido" class="flex min-h-screen flex-col items-center justify-center px-4 py-10 sm:px-6">
        <section class="w-full max-w-lg rounded-2xl border border-slate-100 bg-white p-6 shadow-sm sm:p-10" aria-labelledby="titulo">
            <x-marca class="mb-8" />
            {{ $slot }}
        </section>
        <p class="mt-7 text-center text-xs text-slate-500">SIGO · Sistema Integral de Gestión Operativa</p>
    </main>
</body>
</html>
