{{-- Fase 2 (G): página de error autónoma (sin sesión, base de datos ni assets), con lenguaje claro y sin detalles técnicos. --}}
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $titulo }} · SIGO</title>
    <style>
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; background: #f8fafc; color: #0f172a;
            font-family: 'Segoe UI', system-ui, sans-serif; padding: 1rem; box-sizing: border-box; }
        main { max-width: 32rem; width: 100%; background: #fff; border: 1px solid #e2e8f0; border-radius: 1rem; padding: 2rem; box-shadow: 0 1px 2px rgb(0 0 0 / .05); }
        .codigo { font-size: .8rem; font-weight: 700; color: #1d4ed8; letter-spacing: .05em; text-transform: uppercase; }
        h1 { font-size: 1.5rem; margin: .5rem 0 .75rem; }
        p { color: #475569; line-height: 1.6; font-size: .95rem; }
        a { display: inline-block; margin-top: 1rem; background: #1d4ed8; color: #fff; padding: .7rem 1.2rem; border-radius: .5rem; text-decoration: none; font-weight: 600; }
        a:focus-visible { outline: 2px solid #1d4ed8; outline-offset: 2px; }
    </style>
</head>
<body>
    <main>
        <p class="codigo">SIGO · {{ $codigo }}</p>
        <h1>{{ $titulo }}</h1>
        <p>{{ $mensaje }}</p>
        <a href="{{ url('/') }}">Volver al inicio</a>
    </main>
</body>
</html>
