<?php

namespace Tests\Unit\Certificacion;

use App\Actions\Proyectos\GestionProveedores;
use PHPUnit\Framework\TestCase;

/**
 * E2.3D (P6) — normalización de claves de nombre en la aplicación (sin base de datos).
 *
 * GestionProveedores::clave (razón social, nombre vigente de hitos/entregables, referencia de contrato) solo recorta,
 * colapsa espacios y pasa a minúsculas. Tildes, «ñ», formas Unicode (NFC/NFD), ligaduras y «ß» se conservan: en Percona
 * la colación utf8mb4_unicode_ci de la columna UNIQUE las trata como iguales; en SQLite (BINARY) son distintas.
 * Esta prueba fija el comportamiento actual de la aplicación; la divergencia entre motores queda documentada (E2.3D).
 */
class ColacionesE23DTest extends TestCase
{
    public function test_clave_normaliza_mayusculas_y_espacios_en_ambos_motores_por_igual(): void
    {
        foreach (['  Distribuidora   JOSÉ  Pérez S.A. ', "Distribuidora\tJosé\nPérez S.A.", 'distribuidora josé pérez s.a.'] as $variante) {
            $this->assertSame('distribuidora josé pérez s.a.', GestionProveedores::clave($variante));
        }
        $this->assertSame('ñandú', GestionProveedores::clave('ÑANDÚ'));
    }

    public function test_clave_conserva_tildes_formas_unicode_y_ligaduras_que_solo_percona_iguala(): void
    {
        $pares = [
            ['José Pérez', 'Jose Perez'],
            ['Ñandú', 'Nandu'],
            ["Jos\u{00E9}", "Jose\u{0301}"],   // NFC frente a NFD
            ['ﬁnanzas', 'finanzas'],
            ['Straße', 'Strasse'],
        ];
        foreach ($pares as [$a, $b]) {
            $this->assertNotSame(GestionProveedores::clave($a), GestionProveedores::clave($b), "{$a} / {$b}");
        }
    }
}
