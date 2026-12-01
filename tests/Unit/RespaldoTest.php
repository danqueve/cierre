<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Reglas de clasificación de columnas del respaldo (includes/respaldo.php). Los valores de "Extra" son los que
 * devuelven MySQL 8.4 y MariaDB 11.4 en SHOW COLUMNS; el error de omitir DEFAULT_GENERATED ya ocurrió una vez
 * (se perdían los valores de creado_en al restaurar) y las tablas TEMPORARY no lo reproducen, por eso se prueba acá.
 */
final class RespaldoTest extends TestCase
{
    /** @dataProvider columnasGeneradas */
    public function test_reconoce_las_columnas_generadas_de_verdad(string $extra): void
    {
        $this->assertTrue(respaldo_es_columna_generada($extra), $extra);
    }

    public static function columnasGeneradas(): array
    {
        return [
            'MySQL virtual'          => ['VIRTUAL GENERATED'],
            'MySQL almacenada'       => ['STORED GENERATED'],
            'MariaDB 10.2+ virtual'  => ['VIRTUAL GENERATED'],
            'MariaDB vieja'          => ['PERSISTENT'],
            'en minúsculas'          => ['stored generated'],
        ];
    }

    /** @dataProvider columnasComunes */
    public function test_no_confunde_una_columna_comun_con_una_generada(string $extra): void
    {
        $this->assertFalse(respaldo_es_columna_generada($extra), "'$extra' es una columna común: se tiene que guardar");
    }

    public static function columnasComunes(): array
    {
        return [
            'vacía'                              => [''],
            'autoincremental'                    => ['auto_increment'],
            'DEFAULT CURRENT_TIMESTAMP (MySQL 8)' => ['DEFAULT_GENERATED'],
            'default con on update'              => ['DEFAULT_GENERATED on update CURRENT_TIMESTAMP'],
            'solo on update'                     => ['on update CURRENT_TIMESTAMP'],
        ];
    }

    /** @dataProvider tipos */
    public function test_clasifica_cada_tipo_por_su_nombre_base(string $tipo, string $esperado): void
    {
        $this->assertSame($esperado, respaldo_forma_de_tipo($tipo), $tipo);
    }

    public static function tipos(): array
    {
        return [
            'bit'                       => ['bit(8)', 'bit'],
            'bit(1)'                    => ['bit(1)', 'bit'],
            'blob'                      => ['blob', 'hex'],
            'tinyblob'                  => ['tinyblob', 'hex'],
            'mediumblob'                => ['mediumblob', 'hex'],
            'longblob'                  => ['longblob', 'hex'],
            'binary'                    => ['binary(16)', 'hex'],
            'varbinary'                 => ['varbinary(255)', 'hex'],
            'enum que contiene "bit"'   => ["enum('orbital','manual')", 'texto'],
            'enum que contiene "blob"'  => ["enum('blob','x')", 'texto'],
            'set que contiene "binary"' => ["set('binary','bit')", 'texto'],
            'texto'                     => ['text', 'texto'],
            'varchar'                   => ['varchar(255)', 'texto'],
            'entero'                    => ['int', 'texto'],
            'tinyint(1)'                => ['tinyint(1)', 'texto'],
            'decimal'                   => ['decimal(10,2)', 'texto'],
            'datetime'                  => ['datetime', 'texto'],
            'json'                      => ['json', 'texto'],
        ];
    }

    public function test_el_identificador_escapa_las_comillas_invertidas(): void
    {
        $this->assertSame('`zonas`', respaldo_identificador('zonas'));
        $this->assertSame('`raro``nombre`', respaldo_identificador('raro`nombre'));
    }
}
