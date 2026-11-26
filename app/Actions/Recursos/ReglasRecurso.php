<?php

namespace App\Actions\Recursos;

use App\Enums\CategoriaRecurso;
use App\Enums\EstadoRecurso;
use App\Enums\TipoRecurso;
use Illuminate\Validation\ValidationException;

/**
 * M9.1: reglas de integridad del recurso aplicadas en las acciones (también ante llamadas directas que no
 * pasan por el Form Request). Devuelve los atributos normalizados que se pueden persistir.
 *
 * - Individual: una unidad identificable (capacidad 1, sin unidad de medida). Se rechaza cualquier otro valor.
 * - Por cantidad: unidades equivalentes e indivisibles; capacidad entera positiva y unidad de conteo o medida
 *   física. No se admite dinero: un recurso no es un importe ni un consumo de inventario (RF-078 fuera de alcance).
 * - El estado «inactivo» solo lo asigna InactivarRecurso; la ocupación nunca se escribe en el recurso.
 * - Con un activo M3 vinculado, marca, modelo y número de serie se leen de la ficha del activo.
 */
class ReglasRecurso
{
    public const CANTIDAD_MAXIMA = 1000000;

    public const PATRON_CODIGO = '/^[A-Z0-9](?:[A-Z0-9-]{0,18}[A-Z0-9])?$/';

    /** Letras (con tildes), espacios y puntos: «unidades», «m», «juegos», «kg». Sin cifras ni símbolos. */
    public const PATRON_UNIDAD = '/^\p{L}[\p{L} .]{0,19}$/u';

    private const UNIDADES_MONETARIAS = ['lempira', 'lempiras', 'hnl', 'usd', 'dolar', 'dolares', 'dólar', 'dólares',
        'moneda', 'monedas', 'pesos', 'euro', 'euros', 'lps'];

    public static function codigo(mixed $codigo): string
    {
        $normalizado = is_string($codigo) ? mb_strtoupper(trim($codigo)) : '';
        if (! preg_match(self::PATRON_CODIGO, $normalizado)) {
            throw ValidationException::withMessages(['codigo' => 'El código debe tener de 1 a 20 letras mayúsculas, cifras o guiones, sin empezar ni terminar en guion.']);
        }

        return $normalizado;
    }

    /**
     * @param  array<string, mixed>  $datos
     * @return array<string, mixed>
     */
    public static function normalizar(array $datos): array
    {
        $texto = fn (string $campo) => is_string($datos[$campo] ?? null) && trim($datos[$campo]) !== '' ? trim($datos[$campo]) : null;
        $nombre = $texto('nombre');
        if ($nombre === null || mb_strlen($nombre) < 3 || mb_strlen($nombre) > 150) {
            throw ValidationException::withMessages(['nombre' => 'Indica el nombre del recurso (de 3 a 150 caracteres).']);
        }
        $categoria = CategoriaRecurso::tryFrom((string) ($datos['categoria'] ?? ''));
        if ($categoria === null) {
            throw ValidationException::withMessages(['categoria' => 'Selecciona una categoría válida.']);
        }
        $tipo = TipoRecurso::tryFrom((string) ($datos['tipo'] ?? ''));
        if ($tipo === null) {
            throw ValidationException::withMessages(['tipo' => 'Selecciona una modalidad válida: individual o por cantidad.']);
        }
        $estado = EstadoRecurso::tryFrom((string) ($datos['estado'] ?? ''));
        if ($estado === null || ! in_array($estado, EstadoRecurso::editables(), true)) {
            throw ValidationException::withMessages(['estado' => 'Selecciona un estado administrativo válido. La inactivación se registra con su propio motivo.']);
        }

        $cantidad = $datos['cantidad_total'] ?? null;
        $entera = is_int($cantidad) || (is_string($cantidad) && preg_match('/^-?\d+$/', $cantidad));
        $cantidad = $entera ? (int) $cantidad : null;
        $unidad = $texto('unidad');
        if ($tipo === TipoRecurso::Individual) {
            if ($cantidad !== 1) {
                throw ValidationException::withMessages(['cantidad_total' => 'Un recurso individual tiene capacidad 1: es una unidad identificable que no se comparte.']);
            }
            if ($unidad !== null) {
                throw ValidationException::withMessages(['unidad' => 'Un recurso individual no lleva unidad de medida.']);
            }
        } else {
            if ($cantidad === null || $cantidad < 1 || $cantidad > self::CANTIDAD_MAXIMA) {
                throw ValidationException::withMessages(['cantidad_total' => 'La capacidad total debe ser un número entero entre 1 y '.number_format(self::CANTIDAD_MAXIMA, 0, ',', '.').'.']);
            }
            if ($unidad === null || ! preg_match(self::PATRON_UNIDAD, $unidad)
                || in_array(mb_strtolower(rtrim($unidad, '.')), self::UNIDADES_MONETARIAS, true)) {
                throw ValidationException::withMessages(['unidad' => 'Indica una unidad de conteo o medida física (por ejemplo, «unidades» o «juegos»), sin cifras, símbolos ni monedas.']);
            }
        }

        $activoId = self::id($datos['activo_id'] ?? null);
        $marca = $texto('marca_modelo');
        $serie = $texto('numero_serie');
        if ($activoId !== null) {
            if ($tipo !== TipoRecurso::Individual) {
                throw ValidationException::withMessages(['activo_id' => 'Solo un recurso individual puede representar un activo M3; uno por cantidad no es un equipo único.']);
            }
            if ($marca !== null || $serie !== null) {
                throw ValidationException::withMessages(['numero_serie' => 'Con un activo vinculado, marca, modelo y número de serie se consultan en la ficha del activo (M3). Deja estos campos vacíos.']);
            }
        }
        foreach (['marca_modelo' => [$marca, 150], 'numero_serie' => [$serie, 100], 'ubicacion' => [$texto('ubicacion'), 150],
            'descripcion' => [$texto('descripcion'), 2000], 'observaciones' => [$texto('observaciones'), 2000]] as $campo => [$valor, $maximo]) {
            if ($valor !== null && mb_strlen($valor) > $maximo) {
                throw ValidationException::withMessages([$campo => "Máximo {$maximo} caracteres."]);
            }
        }

        return [
            'nombre' => $nombre,
            'categoria' => $categoria->value,
            'tipo' => $tipo->value,
            'marca_modelo' => $marca,
            'numero_serie' => $serie,
            'cantidad_total' => $cantidad,
            'unidad' => $unidad,
            'estado' => $estado->value,
            'ubicacion' => $texto('ubicacion'),
            'descripcion' => $texto('descripcion'),
            'observaciones' => $texto('observaciones'),
            'area_id' => self::id($datos['area_id'] ?? null) ?? throw ValidationException::withMessages(['area_id' => 'Selecciona un área activa.']),
            'proceso_id' => self::id($datos['proceso_id'] ?? null),
            'subarea_id' => self::id($datos['subarea_id'] ?? null),
            'activo_id' => $activoId,
        ];
    }

    private static function id(mixed $valor): ?int
    {
        if ($valor === null || $valor === '') {
            return null;
        }
        if (is_int($valor) || (is_string($valor) && ctype_digit($valor))) {
            return (int) $valor > 0 ? (int) $valor : null;
        }

        throw ValidationException::withMessages(['area_id' => 'Los identificadores deben ser números enteros.']);
    }
}
