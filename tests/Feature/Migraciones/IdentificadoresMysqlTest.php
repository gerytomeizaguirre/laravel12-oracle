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

    public function test_las_claves_foraneas_corregidas_mantienen_referencia_y_restriccion(): void
    {
        $esperadas = [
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
