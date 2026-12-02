<?php

namespace App\Support\Reportes;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * Directorio temporal privado de una sola generación (fuera de public/ y de storage/app): nombre aleatorio, permisos 0700 y
 * borrado garantizado al terminar o fallar (usar(): finally). Nunca se comparte entre usuarios ni solicitudes.
 */
final class DirectorioTemporal
{
    /**
     * Base propia del usuario del sistema y de la instalación: en un servidor con varios sitios el directorio temporal es
     * compartido y una base común creada por otro usuario (0700) impedía generar reportes (mkdir: Permission denied).
     */
    public static function base(): string
    {
        $usuario = function_exists('posix_geteuid') ? (string) posix_geteuid() : preg_replace('/[^A-Za-z0-9_-]/', '', get_current_user());
        $instalacion = substr(hash('sha256', base_path()), 0, 12);

        return rtrim(sys_get_temp_dir(), '\\/').DIRECTORY_SEPARATOR.'sigo-reportes-'.$usuario.'-'.$instalacion;
    }

    /**
     * @template T
     *
     * @param  callable(string): T  $trabajo
     * @return T
     */
    public static function usar(callable $trabajo): mixed
    {
        $base = self::base();
        if (! is_dir($base) && ! @mkdir($base, 0700, true) && ! is_dir($base)) {
            throw new RuntimeException('No se pudo preparar el directorio temporal de reportes.');
        }
        $directorio = $base.DIRECTORY_SEPARATOR.bin2hex(random_bytes(16));
        if (! mkdir($directorio, 0700)) {
            throw new RuntimeException('No se pudo preparar el directorio temporal de reportes.');
        }

        try {
            return $trabajo($directorio);
        } finally {
            self::borrar($directorio);
        }
    }

    private static function borrar(string $directorio): void
    {
        if (! is_dir($directorio)) {
            return;
        }
        $elementos = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directorio, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($elementos as $elemento) {
            $elemento->isDir() ? @rmdir($elemento->getPathname()) : @unlink($elemento->getPathname());
        }
        @rmdir($directorio);
    }
}
