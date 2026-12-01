<?php

declare(strict_types=1);

namespace Tests\Db;

use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * El respaldo (includes/respaldo.php) tiene que restaurar EXACTAMENTE lo que se guardó, también con los tipos y
 * los datos incómodos. Se prueba con tablas TEMPORALES de la sesión: no tocan ninguna tabla real ni se ven desde afuera.
 */
final class RespaldoDbTest extends TestCase
{
    use ConexionDb;

    public static function setUpBeforeClass(): void
    {
        self::conectarOSaltar(1);
    }

    private const ORIGINAL = 'zz_respaldo_original';
    private const RESTAURADA = 'zz_respaldo_restaurada';

    private function crearTablaIncomoda(): void
    {
        self::$pdo->exec('DROP TEMPORARY TABLE IF EXISTS ' . self::ORIGINAL);
        self::$pdo->exec('DROP TEMPORARY TABLE IF EXISTS ' . self::RESTAURADA);
        self::$pdo->exec(
            "CREATE TEMPORARY TABLE " . self::ORIGINAL . " (
               id INT AUTO_INCREMENT PRIMARY KEY,
               estado ENUM('orbital','manual','binario') NOT NULL DEFAULT 'manual',
               texto TEXT NULL,
               monto DECIMAL(12,2) NULL,
               bin VARBINARY(16) NULL,
               bits BIT(8) NULL,
               doble DECIMAL(12,2) AS (monto * 2) STORED,
               largo INT AS (CHAR_LENGTH(texto)) VIRTUAL,
               fecha DATETIME NULL,
               razon DOUBLE NULL,
               creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
               modificado TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
        $ins = self::$pdo->prepare('INSERT INTO ' . self::ORIGINAL . ' (estado, texto, monto, bin, bits, fecha, razon, creado) VALUES (?, ?, ?, ?, CAST(? AS UNSIGNED), ?, ?, ?)');
        // comillas, barras invertidas, saltos de línea, tabulación, acentos, emoji, vacíos, nulos, bits y binarios
        $ins->execute(['orbital', "Comillas ' y \" y barra \\ final\\", '1234.50', "\x00\xff\x10", 170, '2026-11-30 23:59:59', '0.30000000000000004', '2020-01-02 03:04:05']);
        $ins->execute(['binario', "Línea 1\nLínea 2\r\tñandú ✓ 😀", null, null, null, null, '1.0E+25', '2021-05-06 07:08:09']);
        $ins->execute(['manual', '', '0.00', '', 0, '2026-01-01 00:00:00', '0.3333333333333333', '2022-12-31 23:59:59']);
        $ins->execute(['manual', null, '-5.25', "'\"\\", 255, null, null, '2023-03-03 03:03:03']);
    }

    /** Vuelca la tabla original, la deja como "restaurada" ejecutando el SQL del respaldo y devuelve ese SQL. */
    private function respaldarYRestaurar(): string
    {
        $ruta = tempnam(sys_get_temp_dir(), 'respaldo_');
        $gz = gzopen($ruta, 'wb6');
        $escritas = respaldo_volcar_tabla(self::$pdo, $gz, self::ORIGINAL);
        gzclose($gz);
        $this->assertSame(4, $escritas);

        $sql = (string)gzdecode((string)file_get_contents($ruta));
        @unlink($ruta);
        // El SQL recrea la tabla con su propio nombre: se lo cambia para compararla con la original
        $sql = str_replace('`' . self::ORIGINAL . '`', '`' . self::RESTAURADA . '`', $sql);
        self::$pdo->exec($sql);
        return $sql;
    }

    private function checksum(string $tabla): string
    {
        return (string)self::$pdo->query('CHECKSUM TABLE ' . $tabla)->fetch()['Checksum'];
    }

    public function test_la_tabla_restaurada_es_identica_a_la_original(): void
    {
        $this->crearTablaIncomoda();
        $this->respaldarYRestaurar();

        $this->assertSame($this->checksum(self::ORIGINAL), $this->checksum(self::RESTAURADA));
    }

    public function test_los_bit_se_restauran_como_numero_y_no_como_texto(): void
    {
        $this->crearTablaIncomoda();
        $sql = $this->respaldarYRestaurar();

        $bits = self::$pdo->query('SELECT bits + 0 AS n FROM ' . self::RESTAURADA . ' ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
        // PHP 8.4 entrega los enteros como int y las versiones anteriores como texto: se compara como texto
        $this->assertSame(['170', null, '0', '255'], array_map(static fn ($v) => $v === null ? null : (string)$v, $bits));
        $this->assertStringNotContainsString('0x313730', $sql, 'el BIT 170 no se escribe como los bytes del texto "170"');
    }

    public function test_un_enum_que_menciona_bit_no_se_trata_como_binario(): void
    {
        $this->crearTablaIncomoda();
        $sql = $this->respaldarYRestaurar();

        $estados = self::$pdo->query('SELECT estado FROM ' . self::RESTAURADA . ' ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(['orbital', 'binario', 'manual', 'manual'], $estados);
        // La base convertiría igual un literal hexadecimal a ENUM, así que se mira cómo se escribió: como texto, no como bytes
        $this->assertStringContainsString("('1', 'orbital', ", $sql);
        $this->assertStringNotContainsString('0x' . bin2hex('orbital'), $sql);
    }

    public function test_las_columnas_generadas_no_se_escriben_y_se_recalculan(): void
    {
        $this->crearTablaIncomoda();
        $sql = $this->respaldarYRestaurar();

        $this->assertStringContainsString('INSERT INTO `' . self::RESTAURADA . '` (`id`, `estado`, `texto`, `monto`, `bin`, `bits`, `fecha`, `razon`, `creado`, `modificado`)', $sql);
        $this->assertStringNotContainsString('`doble`, ', substr($sql, (int)strpos($sql, 'INSERT INTO')), 'la columna generada no va en el INSERT');
        $doble = self::$pdo->query('SELECT doble FROM ' . self::RESTAURADA . ' WHERE id = 1')->fetchColumn();
        $this->assertSame('2469.00', $doble);
    }

    public function test_los_double_se_restauran_sin_perder_precision(): void
    {
        $this->crearTablaIncomoda();
        $this->respaldarYRestaurar();

        $original = self::$pdo->query('SELECT razon FROM ' . self::ORIGINAL . ' ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
        $restaurado = self::$pdo->query('SELECT razon FROM ' . self::RESTAURADA . ' ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame($original, $restaurado);
        // 0.1 + 0.2 no es exactamente 0.3 y 1/3 tiene 16 dígitos: con redondeo a 14 dígitos no volverían iguales
        $this->assertNotSame(0.3, (float)$restaurado[0]);
        $this->assertEqualsWithDelta(1 / 3, (float)$restaurado[2], 0.0);
    }

    public function test_las_columnas_con_default_current_timestamp_conservan_su_valor_guardado(): void
    {
        $this->crearTablaIncomoda();
        $sql = $this->respaldarYRestaurar();

        // "DEFAULT_GENERATED" (MySQL 8) no es una columna generada: si se omitiera, la restauración la rellenaría con la fecha de hoy
        $this->assertStringContainsString('`creado`', substr($sql, (int)strpos($sql, 'INSERT INTO')));
        $creados = self::$pdo->query('SELECT creado FROM ' . self::RESTAURADA . ' ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(['2020-01-02 03:04:05', '2021-05-06 07:08:09', '2022-12-31 23:59:59', '2023-03-03 03:03:03'], $creados);
    }

    public function test_el_texto_con_saltos_comillas_y_emoji_vuelve_byte_por_byte(): void
    {
        $this->crearTablaIncomoda();
        $this->respaldarYRestaurar();

        $original = self::$pdo->query('SELECT HEX(texto) FROM ' . self::ORIGINAL . ' ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
        $restaurado = self::$pdo->query('SELECT HEX(texto) FROM ' . self::RESTAURADA . ' ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame($original, $restaurado);
    }

    public function test_leer_un_respaldo_cortado_se_detecta(): void
    {
        $ruta = tempnam(sys_get_temp_dir(), 'respaldo_');
        $gz = gzopen($ruta, 'wb6');
        gzwrite($gz, "-- Respaldo\n-- @filas zonas=9\n");   // sin el pie "-- @fin"
        gzclose($gz);

        try {
            respaldo_leer($ruta);
            $this->fail('Un respaldo sin pie debería rechazarse.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('incompleto', $e->getMessage());
        } finally {
            @unlink($ruta);
        }
    }

    public function test_leer_un_respaldo_completo_devuelve_las_filas_por_tabla(): void
    {
        $ruta = tempnam(sys_get_temp_dir(), 'respaldo_');
        $gz = gzopen($ruta, 'wb6');
        gzwrite($gz, "-- Respaldo\n-- @filas zonas=9\n-- @filas usuarios=5\n-- @fin\n");
        gzclose($gz);

        $this->assertSame(['zonas' => 9, 'usuarios' => 5], respaldo_leer($ruta)['filas']);
        @unlink($ruta);
    }

    public function test_el_listado_de_tablas_no_incluye_las_temporales(): void
    {
        $this->crearTablaIncomoda();
        $this->assertNotContains(self::ORIGINAL, respaldo_listar_tablas(self::$pdo));
    }
}
