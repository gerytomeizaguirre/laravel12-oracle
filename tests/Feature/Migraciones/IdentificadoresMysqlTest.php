<?php

namespace Tests\Feature\Migraciones;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * MySQL/Percona limita los identificadores a 64 caracteres. SQLite no, de modo que estas pruebas evitan que vuelva a
 * entrar un índice con nombre automático demasiado largo y fijan los nombres explícitos de las restricciones únicas
 * corregidas (las claves foráneas se verifican sobre Percona: SQLite no conserva su nombre).
 */
class IdentificadoresMysqlTest extends TestCase
{
    use RefreshDatabase;

    public function test_ningun_indice_supera_64_caracteres(): void
    {
        $largos = DB::table('sqlite_master')->where('type', 'index')->pluck('name')
            ->filter(fn (string $nombre) => ! str_starts_with($nombre, 'sqlite_autoindex_') && strlen($nombre) > 64)
            ->values()->all();

        $this->assertSame([], $largos);
    }

    public function test_las_restricciones_unicas_corregidas_conservan_su_tabla_y_columna(): void
    {
        $esperados = [
            'sol_cierre_comp_abierta_unique' => ['solicitudes_cierre_compromiso', 'abierta_compromiso_presupuestario_id'],
            // La tabla hermana conserva su nombre automático (cabe en 64 caracteres).
            'solicitudes_anulacion_gasto_abierta_gasto_id_unique' => ['solicitudes_anulacion_gasto', 'abierta_gasto_id'],
            'evid_corr_econ_sol_anul_pago_unique' => ['evidencias_correccion_economica', 'solicitud_anulacion_pago_id'],
            'evid_corr_econ_sol_cierre_comp_unique' => ['evidencias_correccion_economica', 'solicitud_cierre_compromiso_id'],
        ];

        foreach ($esperados as $indice => [$tabla, $columna]) {
            $fila = DB::selectOne('SELECT tbl_name, sql FROM sqlite_master WHERE type = ? AND name = ?', ['index', $indice]);
            $this->assertNotNull($fila, "Falta el índice {$indice}");
            $this->assertSame($tabla, $fila->tbl_name);
            $this->assertStringContainsString('unique index', strtolower($fila->sql));
            $this->assertSame([$columna], array_column(DB::select("PRAGMA index_info('{$indice}')"), 'name'));
        }
    }

    public function test_las_claves_foraneas_corregidas_mantienen_referencia_y_restriccion(): void
    {
        $esperadas = [
            ['solicitudes_cierre_compromiso', 'compromiso_presupuestario_id', 'compromisos_presupuestarios'],
            ['solicitudes_cierre_compromiso', 'abierta_compromiso_presupuestario_id', 'compromisos_presupuestarios'],
            ['evidencias_correccion_economica', 'solicitud_anulacion_pago_id', 'solicitudes_anulacion_pago'],
            ['evidencias_correccion_economica', 'solicitud_cierre_compromiso_id', 'solicitudes_cierre_compromiso'],
            ['eventos_designacion_contractual', 'designacion_contractual_id', 'designaciones_contractuales'],
            ['correcciones_periodo_indisponibilidad', 'periodo_indisponibilidad_id', 'periodos_indisponibilidad'],
        ];

        foreach ($esperadas as [$tabla, $columna, $referida]) {
            $fk = collect(DB::select("PRAGMA foreign_key_list('{$tabla}')"))->firstWhere('from', $columna);
            $this->assertNotNull($fk, "Falta la clave foránea {$tabla}.{$columna}");
            $this->assertSame($referida, $fk->table);
            $this->assertSame('id', $fk->to);
            $this->assertSame('RESTRICT', $fk->on_delete);
        }
    }
}
