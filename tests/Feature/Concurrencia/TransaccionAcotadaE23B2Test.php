<?php

namespace Tests\Feature\Concurrencia;

use App\Support\Concurrencia\TransaccionAcotada;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

/**
 * E2.3B.2: criterio de reintento de TransaccionAcotada con errores MySQL simulados sobre SQLite :memory:.
 * En SQLite no se toca innodb_lock_wait_timeout (solo MySQL/MariaDB); esa parte se verifica en Percona (T3).
 */
class TransaccionAcotadaE23B2Test extends TestCase
{
    use SimulaErroresMysql;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configurarConexionMysqlSimulada();
        Schema::create('prueba_e23b2', function (Blueprint $t): void {
            $t->id();
            $t->unsignedInteger('n')->default(0);
        });
    }

    /** Ejecuta con 3 intentos; el intento n lanza $errores[n-1] tras escribir una fila, o confirma si no hay error. */
    private function ejecutar(array $errores, int &$llamadas, int &$confirmados): mixed
    {
        return TransaccionAcotada::ejecutar(function () use ($errores, &$llamadas, &$confirmados) {
            $llamadas++;
            DB::table('prueba_e23b2')->insert(['n' => 1]);
            DB::afterCommit(function () use (&$confirmados): void {
                $confirmados++;
            });
            if (isset($errores[$llamadas - 1])) {
                throw $errores[$llamadas - 1];
            }

            return 'hecho';
        }, 3, 5);
    }

    public function test_interbloqueo_se_reintenta_hasta_recuperarse_sin_restos_de_intentos_revertidos(): void
    {
        [$llamadas, $confirmados] = [0, 0];

        $this->assertSame('hecho', $this->ejecutar([$this->interbloqueo(), $this->interbloqueo()], $llamadas, $confirmados));

        $this->assertSame(3, $llamadas);
        $this->assertSame(1, DB::table('prueba_e23b2')->count(), 'Solo persiste la escritura del intento confirmado.');
        $this->assertSame(1, $confirmados, 'Los callbacks afterCommit de intentos revertidos se descartan.');
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_interbloqueo_persistente_se_propaga_despues_del_tercer_intento(): void
    {
        [$llamadas, $confirmados] = [0, 0];

        try {
            $this->ejecutar(array_fill(0, 5, $this->interbloqueo()), $llamadas, $confirmados);
            $this->fail('Debía propagarse el tercer interbloqueo.');
        } catch (QueryException $e) {
            $this->assertSame(1213, $e->errorInfo[1]);
        }

        $this->assertSame([3, 0, 0, 0], [$llamadas, DB::table('prueba_e23b2')->count(), $confirmados, DB::transactionLevel()]);
    }

    public function test_espera_agotada_no_se_repite(): void
    {
        [$llamadas, $confirmados] = [0, 0];

        try {
            $this->ejecutar(array_fill(0, 3, $this->esperaAgotada()), $llamadas, $confirmados);
            $this->fail('Debía propagarse la espera agotada.');
        } catch (QueryException $e) {
            $this->assertSame(1205, $e->errorInfo[1]);
        }

        $this->assertSame([1, 0, 0, 0], [$llamadas, DB::table('prueba_e23b2')->count(), $confirmados, DB::transactionLevel()]);
    }

    public function test_espera_agotada_despues_de_un_interbloqueo_detiene_los_reintentos(): void
    {
        [$llamadas, $confirmados] = [0, 0];

        $this->expectException(QueryException::class);
        try {
            $this->ejecutar([$this->interbloqueo(), $this->esperaAgotada(), $this->interbloqueo()], $llamadas, $confirmados);
        } finally {
            $this->assertSame([2, 0, 0], [$llamadas, DB::table('prueba_e23b2')->count(), DB::transactionLevel()]);
        }
    }

    public function test_un_texto_de_interbloqueo_sin_codigo_mysql_no_se_reintenta(): void
    {
        [$llamadas, $confirmados] = [0, 0];

        $this->expectException(RuntimeException::class);
        try {
            $this->ejecutar(array_fill(0, 3, new RuntimeException('Deadlock found when trying to get lock')), $llamadas, $confirmados);
        } finally {
            $this->assertSame([1, 0], [$llamadas, DB::table('prueba_e23b2')->count()]);
        }
    }

    public function test_otros_errores_sql_y_validaciones_no_se_reintentan(): void
    {
        foreach ([$this->claveForanea(), $this->unicidad(), ValidationException::withMessages(['x' => 'no'])] as $error) {
            [$llamadas, $confirmados] = [0, 0];
            try {
                $this->ejecutar(array_fill(0, 3, $error), $llamadas, $confirmados);
                $this->fail('Debía propagarse '.$error::class);
            } catch (QueryException|ValidationException $e) {
                $this->assertSame($error, $e);
            }
            $this->assertSame([1, 0, 0], [$llamadas, DB::table('prueba_e23b2')->count(), DB::transactionLevel()]);
        }
    }

    public function test_interbloqueo_dentro_de_una_transaccion_externa_no_se_reintenta(): void
    {
        [$llamadas, $confirmados, $exteriores] = [0, 0, 0];

        try {
            DB::transaction(function () use (&$llamadas, &$confirmados, &$exteriores) {
                $exteriores++;

                return $this->ejecutar(array_fill(0, 3, $this->interbloqueo()), $llamadas, $confirmados);
            }, 3);
            $this->fail('El interbloqueo anidado debía llegar al propietario.');
        } catch (DeadlockException $e) {
            $this->assertSame(1213, $e->getPrevious()->errorInfo[1]);
        }

        // El propietario (attempts: 3) decide repetir su transacción completa; cada intento suyo ejecuta un único intento interno.
        $this->assertSame([3, 3, 0, 0, 0], [$exteriores, $llamadas, DB::table('prueba_e23b2')->count(), $confirmados, DB::transactionLevel()]);
    }

    public function test_el_propietario_recibe_el_error_y_revierte_toda_su_transaccion(): void
    {
        [$llamadas, $confirmados] = [0, 0];
        $recibida = null;

        try {
            DB::transaction(function () use (&$llamadas, &$confirmados, &$recibida): void {
                DB::table('prueba_e23b2')->insert(['n' => 1]);
                try {
                    $this->ejecutar(array_fill(0, 3, $this->esperaAgotada()), $llamadas, $confirmados);
                } catch (DeadlockException $e) {
                    $recibida = $e;
                }
                throw new RuntimeException('El propietario decide revertir.');
            });
        } catch (RuntimeException $e) {
            $this->assertSame('El propietario decide revertir.', $e->getMessage());
        }

        $this->assertSame(1, $llamadas, 'Sin reintento interno dentro de otra transacción, tampoco ante 1205.');
        $this->assertInstanceOf(DeadlockException::class, $recibida);
        $this->assertSame(1205, $recibida->getPrevious()->errorInfo[1]);
        $this->assertSame([0, 0, 0], [DB::table('prueba_e23b2')->count(), $confirmados, DB::transactionLevel()]);
    }

    public function test_dentro_de_una_transaccion_externa_que_confirma_se_conserva_el_trabajo(): void
    {
        [$llamadas, $confirmados] = [0, 0];

        DB::transaction(function () use (&$llamadas, &$confirmados) {
            return $this->ejecutar([], $llamadas, $confirmados);
        });

        $this->assertSame([1, 1, 1, 0], [$llamadas, DB::table('prueba_e23b2')->count(), $confirmados, DB::transactionLevel()]);
    }
}
