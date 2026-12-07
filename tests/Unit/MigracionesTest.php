<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Detección de migraciones salteadas. En producción se corrió la 007 sin la 006 (y quedó sin la 005): como el sistema
 * miraba solo la migración más alta, no avisó nada y la pantalla de carga fallaba con un error 500.
 */
final class MigracionesTest extends TestCase
{
    private static function raiz(): string
    {
        return dirname(__DIR__, 2);
    }

    private static function leer(string $ruta): string
    {
        return (string)file_get_contents(self::raiz() . '/' . $ruta);
    }

    /** @return array<int, string> número => SQL de cada migración (sin las reversas) */
    private static function migraciones(): array
    {
        $salida = [];
        foreach (glob(self::raiz() . '/db/migraciones/*.sql') ?: [] as $archivo) {
            if (substr($archivo, -13) !== '.rollback.sql') {
                $salida[(int)substr(basename($archivo), 0, 3)] = (string)file_get_contents($archivo);
            }
        }
        ksort($salida);
        return $salida;
    }

    public function test_una_migracion_salteada_se_detecta_aunque_haya_otras_posteriores(): void
    {
        $this->assertSame([5], migraciones_faltantes([0, 1, 2, 3, 4, 6, 7], 7));
        $this->assertSame([5, 6], migraciones_faltantes([0, 1, 2, 3, 4, 7], 7));
    }

    public function test_sin_faltantes_o_sin_nada(): void
    {
        $this->assertSame([], migraciones_faltantes([7, 6, 5, 4, 3, 2, 1, 0], 7));
        $this->assertSame([0, 1, 2], migraciones_faltantes([], 2));
    }

    public function test_el_esquema_requerido_es_el_de_la_ultima_migracion(): void
    {
        preg_match('/const ESQUEMA_REQUERIDO = (\d+);/', self::leer('includes/db.php'), $m);
        $this->assertSame(max(array_keys(self::migraciones())), (int)($m[1] ?? -1));
    }

    public function test_las_funciones_de_semanas_y_rendiciones_preguntan_por_su_migracion(): void
    {
        $archivos = array_merge(glob(self::raiz() . '/*.php') ?: [], glob(self::raiz() . '/includes/*.php') ?: []);
        foreach ($archivos as $archivo) {
            $this->assertDoesNotMatchRegularExpression(
                '/esquema_version\(\$pdo\)\s*[<>]=?\s*ESQUEMA_|\$esquemaActual\s*[<>]=?\s*ESQUEMA_/',
                (string)file_get_contents($archivo),
                basename($archivo) . ': usá migracion_aplicada($pdo, N); la versión más alta no garantiza que esa esté aplicada'
            );
        }
    }

    public function test_el_control_de_migraciones_cubre_cada_migracion_y_cada_clave_con_nombre(): void
    {
        $control = self::leer('db/verificaciones/migraciones.sql');
        foreach (self::migraciones() as $numero => $sql) {
            $this->assertStringContainsString("'" . sprintf('%03d', $numero) . "'", $control, "falta la migración $numero en el control");
            preg_match_all('/(?:CONSTRAINT|UNIQUE KEY)\s+((?:uq|ck|fk)_\w+)/', $sql, $m);
            foreach ($m[1] as $nombre) {
                $this->assertStringContainsString("'$nombre'", $control, "$nombre (migración $numero) no se controla");
            }
        }
    }

    public function test_el_reparador_cubre_las_reglas_de_semanas_y_rendiciones(): void
    {
        $reparador = self::leer('db/reparaciones/tablas_006_007.sql');
        foreach ([6, 7] as $numero) {
            preg_match_all('/CONSTRAINT\s+((?:ck|fk)_\w+)/', self::migraciones()[$numero], $m);
            $this->assertNotEmpty($m[1]);
            foreach ($m[1] as $nombre) {
                $this->assertStringContainsString("ADD CONSTRAINT $nombre ", $reparador, "el reparador no repone $nombre");
            }
        }
    }
}
