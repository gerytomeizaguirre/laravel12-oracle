<?php

namespace App\Support\Seguridad;

use Carbon\Carbon;

/**
 * Contraseñas de un solo uso basadas en el tiempo (TOTP, RFC 6238 sobre HOTP, RFC 4226): HMAC-SHA1, 6 dígitos,
 * intervalos de 30 segundos, compatible con las aplicaciones autenticadoras habituales. Sin dependencias.
 */
final class Totp
{
    public const DIGITOS = 6;

    public const PERIODO = 30;

    private const ALFABETO = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** Secreto aleatorio de 160 bits en base32 (32 caracteres). */
    public static function generarSecreto(): string
    {
        return self::base32(random_bytes(20));
    }

    public static function pasoActual(?int $instante = null): int
    {
        return intdiv($instante ?? Carbon::now()->getTimestamp(), self::PERIODO);
    }

    public static function codigo(string $secreto, int $paso): string
    {
        $hash = hash_hmac('sha1', pack('J', $paso), self::decodificar($secreto), true);
        $desplazamiento = ord($hash[19]) & 0x0F;
        $valor = ((ord($hash[$desplazamiento]) & 0x7F) << 24) | (ord($hash[$desplazamiento + 1]) << 16)
            | (ord($hash[$desplazamiento + 2]) << 8) | ord($hash[$desplazamiento + 3]);

        return str_pad((string) ($valor % (10 ** self::DIGITOS)), self::DIGITOS, '0', STR_PAD_LEFT);
    }

    /**
     * Paso que corresponde al código, con tolerancia de ±$ventana intervalos por desfase de reloj, o null. Un paso igual
     * o anterior a $ultimoUsado se rechaza (el mismo código no se acepta dos veces).
     */
    public static function verificar(string $secreto, string $codigo, ?int $ultimoUsado = null, int $ventana = 1, ?int $instante = null): ?int
    {
        $codigo = preg_replace('/\s+/', '', $codigo) ?? '';
        if (preg_match('/^\d{'.self::DIGITOS.'}$/', $codigo) !== 1) {
            return null;
        }
        $actual = self::pasoActual($instante);
        for ($paso = $actual - $ventana; $paso <= $actual + $ventana; $paso++) {
            if (($ultimoUsado === null || $paso > $ultimoUsado) && hash_equals(self::codigo($secreto, $paso), $codigo)) {
                return $paso;
            }
        }

        return null;
    }

    /** Enlace otpauth:// para el código QR de las aplicaciones autenticadoras. */
    public static function uri(string $secreto, string $cuenta, string $emisor): string
    {
        return 'otpauth://totp/'.rawurlencode($emisor.':'.$cuenta).'?secret='.$secreto.'&issuer='.rawurlencode($emisor)
            .'&algorithm=SHA1&digits='.self::DIGITOS.'&period='.self::PERIODO;
    }

    public static function base32(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }
        $salida = '';
        foreach (str_split($bits, 5) as $grupo) {
            $salida .= self::ALFABETO[bindec(str_pad($grupo, 5, '0'))];
        }

        return $salida;
    }

    public static function decodificar(string $base32): string
    {
        $bits = '';
        foreach (str_split(strtoupper(rtrim($base32, '='))) as $caracter) {
            $posicion = strpos(self::ALFABETO, $caracter);
            if ($posicion === false) {
                continue;
            }
            $bits .= str_pad(decbin($posicion), 5, '0', STR_PAD_LEFT);
        }
        $salida = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $salida .= chr(bindec($byte));
            }
        }

        return $salida;
    }
}
