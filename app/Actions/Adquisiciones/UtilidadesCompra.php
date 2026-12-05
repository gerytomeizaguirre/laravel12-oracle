<?php

namespace App\Actions\Adquisiciones;

use App\Models\Operacion;
use App\Support\ArchivosPrivados;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Adquisiciones, etapa 2: utilidades comunes de cotizaciones, facturas y pagos (token, fechas, textos, documento). */
trait UtilidadesCompra
{
    /** @param  array<string, mixed>  $datos */
    private function token(array $datos): string
    {
        return is_string($datos['token_envio'] ?? null) && Str::isUuid($datos['token_envio']) ? strtolower($datos['token_envio'])
            : throw ValidationException::withMessages(['token_envio' => 'El formulario no es válido. Actualiza la página e inténtalo de nuevo.']);
    }

    private function tokenUsado(): never
    {
        throw ValidationException::withMessages(['token_envio' => 'Este envío ya se utilizó. Actualiza la página e inténtalo de nuevo.']);
    }

    /**
     * Ejecuta el registro; si falla, borra el documento ya guardado (compensación) y traduce un token repetido.
     *
     * @template T
     *
     * @param  callable(?array{ruta: string, nombre_original: string, mime: string, tamano: int}): T  $accion
     * @return T
     */
    private function conDocumento(?UploadedFile $archivo, string $directorio, callable $accion): mixed
    {
        $documento = $archivo === null ? null : ArchivosPrivados::guardar($archivo, $directorio, 'documento');
        try {
            return $accion($documento);
        } catch (UniqueConstraintViolationException) {
            ArchivosPrivados::eliminar($documento ? [$documento['ruta']] : []);
            throw ValidationException::withMessages(['token_envio' => 'Este envío ya se registró. Actualiza la página para ver el resultado.']);
        } catch (\Throwable $e) {
            ArchivosPrivados::eliminar($documento ? [$documento['ruta']] : []);
            throw $e;
        }
    }

    /** Fecha civil AAAA-MM-DD válida dentro de [$desde, $hasta]. */
    private function fecha(mixed $valor, string $campo, string $mensaje, ?string $desde = null, ?string $hasta = null): string
    {
        $fecha = is_string($valor) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $valor) ? $valor : null;
        if ($fecha === null || ! checkdate((int) substr($fecha, 5, 2), (int) substr($fecha, 8, 2), (int) substr($fecha, 0, 4))
            || ($desde !== null && $fecha < $desde) || ($hasta !== null && $fecha > $hasta)) {
            throw ValidationException::withMessages([$campo => $mensaje]);
        }

        return $fecha;
    }

    private function texto(mixed $valor, string $campo, int $minimo, int $maximo, string $mensaje): ?string
    {
        $texto = is_string($valor) ? trim($valor) : '';
        if ($texto === '' && $minimo === 0) {
            return null;
        }
        if (mb_strlen($texto) < max(1, $minimo) || mb_strlen($texto) > $maximo) {
            throw ValidationException::withMessages([$campo => $mensaje]);
        }

        return $texto;
    }

    private function hoy(): string
    {
        return now(Operacion::ZONA)->toDateString();
    }

    private function id(mixed $valor): ?int
    {
        return is_int($valor) || (is_string($valor) && ctype_digit($valor) && $valor !== '') ? (int) $valor : null;
    }

    /** @param  array{ruta: string, nombre_original: string, mime: string, tamano: int}|null  $documento */
    private function columnasDocumento(?array $documento): array
    {
        return $documento === null ? [] : ['documento_ruta' => $documento['ruta'], 'documento_nombre' => $documento['nombre_original'],
            'documento_mime' => $documento['mime'], 'documento_tamano' => $documento['tamano']];
    }
}
