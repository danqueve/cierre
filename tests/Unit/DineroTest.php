<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class DineroTest extends TestCase
{
    /**
     * @dataProvider casosDeRedondeo
     * @param int|float|string|null $valor
     */
    public function test_redondea_a_centavos_con_la_mitad_hacia_arriba($valor, float $esperado): void
    {
        $resultado = redondear($valor);

        $this->assertSame($esperado, $resultado);
    }

    public static function casosDeRedondeo(): array
    {
        return [
            'mitad de centavo sube'                    => [74.055, 74.06],
            'por debajo de la mitad baja'              => [74.054, 74.05],
            'medio centavo exacto'                     => [0.005, 0.01],
            'negativo: la mitad se aleja del cero'     => [-74.055, -74.06],
            'negativo chico'                           => [-0.005, -0.01],
            'ya tiene dos decimales'                   => [1234.5, 1234.5],
            'entero'                                   => [287100, 287100.0],
            'cero'                                     => [0, 0.0],
            'menos de medio centavo negativo es cero'  => [-0.001, 0.0],
            'texto numérico, como lo devuelve la base' => ['1234.505', 1234.51],
            'null cuenta como cero'                    => [null, 0.0],
            'caso clásico del error binario (2.675)'   => [2.675, 2.68],
            'caso clásico del error binario (1.005)'   => [1.005, 1.01],
            'importe grande'                           => [1234567.895, 1234567.9],
        ];
    }

    public function test_el_redondeo_no_depende_de_round_de_php(): void
    {
        // PHP 8.4 cambió el criterio de round(): estos importes tienen que dar lo mismo en cualquier versión.
        $importes = [74.055, 2.675, 1.005, 540000.75 * 6 / 100];

        $resultados = array_map('redondear', $importes);

        $this->assertSame([74.06, 2.68, 1.01, 32400.05], $resultados);
    }
}
