<x-layouts.cuenta title="Solicitudes de préstamo" seccion="Gestión operativa">
    <div class="mb-6">
        <a href="{{ route('recursos.index') }}" class="enlace text-sm">← Recursos</a>
        <h1 class="mt-3 text-3xl font-bold">Préstamos entre áreas y procesos</h1>
        <p class="mt-2 max-w-3xl text-sm text-slate-600">Una solicitud pendiente no reserva capacidad ni permite entregar el recurso. La aprobación independiente requiere la autoridad institucional de D-12.</p>
    </div>
    <x-avisos />
    <div class="grid gap-6 lg:grid-cols-2">
        <section class="panel" aria-labelledby="solicitar-prestamo">
            <h2 id="solicitar-prestamo" class="text-xl font-semibold">Nueva solicitud</h2>
            @if($operaciones->isEmpty())
                <p class="mt-4 text-sm text-slate-600">No tienes órdenes abiertas de tus áreas y procesos asignados.</p>
            @else
                <form method="POST" action="{{ route('prestamos.store') }}" class="mt-5 space-y-4" data-envio-unico>
                    @csrf
                    <input type="hidden" name="token_envio" value="{{ old('token_envio', $token) }}">
                    <div>
                        <label for="codigo_recurso" class="block text-sm font-medium">Código del recurso</label>
                        <input id="codigo_recurso" name="codigo_recurso" value="{{ old('codigo_recurso') }}" required maxlength="30" class="campo mt-1" @if($errors->getBag('prestamo')->has('codigo_recurso')) aria-invalid="true" aria-describedby="error-codigo-recurso" @endif>
                        @if($errors->getBag('prestamo')->has('codigo_recurso'))<p id="error-codigo-recurso" role="alert" class="mt-1 text-sm text-red-700">{{ $errors->getBag('prestamo')->first('codigo_recurso') }}</p>@endif
                    </div>
                    <div>
                        <label for="operacion_id" class="block text-sm font-medium">Orden de destino</label>
                        <select id="operacion_id" name="operacion_id" required class="campo mt-1">
                            <option value="">Selecciona</option>
                            @foreach($operaciones as $operacion)
                                <option value="{{ $operacion->id }}" @selected((string) old('operacion_id') === (string) $operacion->id)>{{ $operacion->codigo }} · {{ $operacion->nombre }}</option>
                            @endforeach
                        </select>
                        @if($errors->getBag('prestamo')->has('operacion_id'))<p role="alert" class="mt-1 text-sm text-red-700">{{ $errors->getBag('prestamo')->first('operacion_id') }}</p>@endif
                    </div>
                    <div>
                        <label for="cantidad_prestamo" class="block text-sm font-medium">Cantidad</label>
                        <input id="cantidad_prestamo" type="number" name="cantidad" value="{{ old('cantidad', 1) }}" min="1" max="1000000" required class="campo mt-1">
                        @if($errors->getBag('prestamo')->has('cantidad'))<p role="alert" class="mt-1 text-sm text-red-700">{{ $errors->getBag('prestamo')->first('cantidad') }}</p>@endif
                    </div>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div><label for="inicio_prestamo" class="block text-sm font-medium">Inicio</label><input id="inicio_prestamo" type="datetime-local" name="inicio" value="{{ old('inicio') }}" required class="campo mt-1"></div>
                        <div><label for="fin_prestamo" class="block text-sm font-medium">Devolución prevista</label><input id="fin_prestamo" type="datetime-local" name="fin" value="{{ old('fin') }}" required class="campo mt-1"></div>
                    </div>
                    @foreach(['inicio', 'fin'] as $campo)
                        @if($errors->getBag('prestamo')->has($campo))<p role="alert" class="text-sm text-red-700">{{ $errors->getBag('prestamo')->first($campo) }}</p>@endif
                    @endforeach
                    <div><label for="finalidad_prestamo" class="block text-sm font-medium">Finalidad</label><textarea id="finalidad_prestamo" name="finalidad" rows="3" minlength="10" maxlength="500" required class="campo mt-1">{{ old('finalidad') }}</textarea>
                        @if($errors->getBag('prestamo')->has('finalidad'))<p role="alert" class="mt-1 text-sm text-red-700">{{ $errors->getBag('prestamo')->first('finalidad') }}</p>@endif
                    </div>
                    <button type="submit" class="boton">Registrar solicitud pendiente</button>
                </form>
            @endif
        </section>
        <section class="panel" aria-labelledby="mis-prestamos">
            <h2 id="mis-prestamos" class="text-xl font-semibold">Mis solicitudes</h2>
            @if($solicitudes->isEmpty())
                <p class="mt-4 text-sm text-slate-600">Todavía no has solicitado préstamos.</p>
            @else
                <div class="mt-4 overflow-x-auto">
                    <table class="min-w-full text-left text-sm">
                        <thead><tr><th scope="col" class="p-2">Recurso</th><th scope="col" class="p-2">Orden</th><th scope="col" class="p-2">Período</th><th scope="col" class="p-2">Estado</th></tr></thead>
                        <tbody>
                            @foreach($solicitudes as $solicitud)
                                <tr class="border-t"><td class="p-2">{{ $solicitud->recurso?->codigo }}</td><td class="p-2">{{ $solicitud->operacion?->codigo }}</td><td class="p-2">{{ $solicitud->inicio->timezone(App\Models\Operacion::ZONA)->format('d/m/Y H:i') }} – {{ $solicitud->fin->timezone(App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}</td><td class="p-2">Pendiente</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                {{ $solicitudes->links() }}
            @endif
        </section>
    </div>
</x-layouts.cuenta>
