<?php

namespace App\Console\Commands;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\Rol;
use App\Models\User;
use App\Rules\LongitudContrasena;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

class CrearAdministrador extends Command
{
    protected $signature = 'sigo:crear-administrador';

    protected $description = 'Crea interactivamente el primer administrador en SQLite local, sin credenciales predeterminadas';

    public function handle(RegistrarAuditoria $auditoria): int
    {
        app()->setLocale('es');
        $conexion = config('database.default');
        $configuracion = config('database.connections.'.$conexion, []);
        $base = $configuracion['database'] ?? '';

        if (! app()->environment(['local', 'testing']) || ($configuracion['driver'] ?? '') !== 'sqlite'
            || ! empty($configuracion['url']) || ($base === ':memory:' && ! app()->environment('testing'))) {
            $this->error('Este comando solo admite SQLite local. No se realizó ningún cambio.');

            return self::FAILURE;
        }

        if (! $this->input->isInteractive()) {
            $this->error('Se requiere una terminal interactiva; no se aceptan credenciales por argumentos.');

            return self::FAILURE;
        }

        if ($base !== ':memory:' && ! is_file($base)) {
            $this->error('La base SQLite configurada no existe. Este comando no crea bases ni ejecuta migraciones.');

            return self::FAILURE;
        }

        if (! Schema::hasColumns('users', ['rol', 'activo']) || ! Schema::hasTable('eventos_auditoria')) {
            $this->error('Faltan las migraciones de M1. Revisa el procedimiento de instalación antes de continuar.');

            return self::FAILURE;
        }

        if (User::where('rol', Rol::Administrador->value)->exists()) {
            $this->error('Ya existe un administrador, incluso si está inactivo. Este comando no modifica cuentas existentes.');

            return self::FAILURE;
        }

        $this->line('Base de destino: '.$base);
        $datos = [
            'name' => trim((string) $this->ask('Nombre completo')),
            'email' => mb_strtolower(trim((string) $this->ask('Correo electrónico'))),
            'password' => $this->secret('Contraseña (mínimo 12 caracteres, mayúscula, minúscula, número y símbolo)', false),
            'password_confirmation' => $this->secret('Confirmar contraseña', false),
        ];
        $validacion = Validator::make($datos, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'confirmed', 'max:72', new LongitudContrasena, Password::defaults()],
        ]);

        if ($validacion->fails()) {
            foreach ($validacion->errors()->all() as $mensaje) {
                $this->error($mensaje);
            }

            return self::FAILURE;
        }

        if (User::whereRaw('lower(email) = ?', [$datos['email']])->exists()) {
            $this->error('Ese correo ya pertenece a una cuenta. No se promoverá ni reemplazará al usuario existente.');

            return self::FAILURE;
        }

        if (! $this->confirm('¿Crear el primer administrador en esta base?', false)) {
            $this->info('Operación cancelada. No se creó ninguna cuenta.');

            return self::SUCCESS;
        }

        try {
            DB::transaction(function () use ($datos, $auditoria) {
                // Revalidar dentro de la transacción. SQLite serializa las escrituras concurrentes.
                if (User::where('rol', Rol::Administrador->value)->exists()) {
                    throw new DomainException('Ya existe un administrador.');
                }
                $usuario = new User;
                $usuario->forceFill([
                    'name' => $datos['name'],
                    'email' => $datos['email'],
                    'password' => $datos['password'],
                    'rol' => Rol::Administrador->value,
                    'activo' => true,
                ])->save();
                $auditoria->registrar('administrador.inicial_creado', $usuario, ['rol', 'activo']);
            });
        } catch (DomainException|QueryException) {
            $this->error('No se creó el administrador. Revisa si otra ejecución creó la cuenta o si la base está ocupada.');

            return self::FAILURE;
        }

        $this->info('Administrador creado. Ya puedes iniciar sesión; la contraseña no se muestra ni se envía.');

        return self::SUCCESS;
    }
}
