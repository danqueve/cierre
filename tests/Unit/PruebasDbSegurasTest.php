<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Las pruebas de tests/Db trabajan sobre la base local y dependen de que el trait ConexionDb abra una transacción
 * en setUp y la revierta en tearDown. Si una clase define su propio setUp/tearDown sin llamar al del trait,
 * la transacción nunca se abre y la prueba deja filas en la base real (ya pasó una vez).
 */
final class PruebasDbSegurasTest extends TestCase
{
    public function test_las_pruebas_de_base_no_pisan_la_transaccion_del_trait(): void
    {
        $archivos = glob(__DIR__ . '/../Db/*Test.php') ?: [];
        $this->assertNotEmpty($archivos);
        foreach ($archivos as $archivo) {
            $codigo = (string)file_get_contents($archivo);
            foreach (['setUp' => 'abrir', 'tearDown' => 'revertir'] as $metodo => $_) {
                if (preg_match('/function\s+' . $metodo . '\s*\(/', $codigo)) {
                    $this->assertMatchesRegularExpression(
                        '/' . $metodo . '\s+as\s+private\s+\w+/',
                        $codigo,
                        basename($archivo) . " define $metodo() y pisa el del trait ConexionDb: usá `use ConexionDb { $metodo as private ...; }` y llamalo"
                    );
                }
            }
        }
    }

    public function test_toda_prueba_que_escribe_en_la_base_comprueba_que_haya_transacciones(): void
    {
        $this->assertStringContainsString("engine <> 'InnoDB'", (string)file_get_contents(__DIR__ . '/../Db/ConexionDb.php'));
        foreach (glob(__DIR__ . '/../Db/*Test.php') ?: [] as $archivo) {
            $codigo = (string)file_get_contents($archivo);
            if (preg_match('/beginTransaction|use ConexionDb/', $codigo)) {
                $this->assertMatchesRegularExpression(
                    '/conectarOSaltar\(|motivo_para_no_escribir\(/',
                    $codigo,
                    basename($archivo) . ' escribe en la base sin comprobar que las tablas tengan transacciones'
                );
            }
        }
    }

    public function test_la_conexion_de_pruebas_usa_el_mismo_modo_estricto_que_la_aplicacion(): void
    {
        $this->assertStringContainsString(
            'STRICT_TRANS_TABLES',
            (string)file_get_contents(__DIR__ . '/../Db/ConexionDb.php')
        );
    }
}
