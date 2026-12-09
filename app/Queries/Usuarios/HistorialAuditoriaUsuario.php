<?php

namespace App\Queries\Usuarios;

use App\Models\User;
use App\Support\Seguridad\ProyeccionAuditoriaEconomica;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class HistorialAuditoriaUsuario
{
    public const ETIQUETAS = [
        'acceso.iniciado' => 'Inició sesión',
        'acceso.cerrado' => 'Cerró sesión',
        'acceso.enlace_enviado' => 'Se envió un enlace de restablecimiento',
        'administrador.inicial_creado' => 'Cuenta creada como administrador inicial',
        'contrasena.actualizada' => 'Cambió su contraseña',
        'contrasena.restablecida' => 'Restableció su contraseña',
        'invitacion.enviada' => 'Se envió la invitación de acceso',
        'invitacion.aceptada' => 'Estableció su contraseña desde la invitación',
        'perfil.actualizado' => 'Actualizó su perfil',
        'usuario.creado' => 'Cuenta creada',
        'usuario.actualizado' => 'Datos de la cuenta modificados',
        'usuario.rol_cambiado' => 'Rol modificado',
        'usuario.activado' => 'Cuenta activada',
        'usuario.desactivado' => 'Cuenta desactivada',
        'area.supervisor_retirado' => 'Retirado de la supervisión de un área',
        'area.aprobador_designado' => 'Designado aprobador técnico de órdenes de un área',
        'area.aprobador_revocado' => 'Revocada su designación como aprobador técnico de un área',
    ];

    private const CAMPOS = [
        'name' => 'nombre', 'email' => 'correo', 'telefono' => 'teléfono',
        'cargo' => 'cargo', 'tarifa_hora' => 'tarifa por hora', 'rol' => 'rol', 'activo' => 'estado', 'area_id' => 'área principal',
    ];

    /** @return Collection<int, object{accion: string, etiqueta: string, detalle: ?string, actor: ?string, fecha: Carbon}> */
    public function recientes(User $usuario, int $limite = 10, ?User $lector = null): Collection
    {
        return DB::table('eventos_auditoria as e')
            ->leftJoin('users as a', 'a.id', '=', 'e.actor_id')
            ->where('e.user_id', $usuario->id)
            ->orderByDesc('e.created_at')->orderByDesc('e.id')
            ->limit($limite)
            ->get(['e.accion', 'e.campos', 'e.valores', 'e.actor_id', 'e.user_id', 'e.created_at', 'a.name as actor'])
            ->map(fn (object $e) => $lector ? app(ProyeccionAuditoriaEconomica::class)->para($lector, $e) : $e)
            ->map(fn (object $e) => (object) [
                'accion' => $e->accion,
                'etiqueta' => $e->accion === 'economia.actividad' ? 'Actuación económica' : (self::ETIQUETAS[$e->accion] ?? $e->accion),
                'detalle' => $this->detalle($e),
                'actor' => $e->actor_id !== null && $e->actor_id !== $e->user_id ? $e->actor : null,
                'fecha' => Carbon::parse($e->created_at),
            ]);
    }

    private function detalle(object $evento): ?string
    {
        $valores = json_decode((string) $evento->valores, true) ?: [];
        if (isset($valores['rol']['antes'], $valores['rol']['despues'])) {
            return 'De '.$valores['rol']['antes'].' a '.$valores['rol']['despues'];
        }

        $campos = array_map(fn (string $c) => self::CAMPOS[$c] ?? $c, json_decode((string) $evento->campos, true) ?: []);

        if ($campos === [] || ! in_array($evento->accion, ['usuario.actualizado', 'perfil.actualizado'], true)) {
            return null;
        }

        return 'Campos: '.implode(', ', $campos);
    }
}
