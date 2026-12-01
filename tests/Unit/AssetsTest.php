<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Los CSS y JS propios se sirven con la fecha del archivo en la URL (includes/assets.php): el servidor los deja en
 * caché hasta 7 días y, sin esto, un main.js viejo guardado en el navegador rompería los botones nuevos.
 */
final class AssetsTest extends TestCase
{
    private static function raiz(): string
    {
        return dirname(__DIR__, 2);
    }

    /** @return list<string> páginas PHP de la raíz y de includes/ */
    private static function paginas(): array
    {
        return array_merge(glob(self::raiz() . '/*.php') ?: [], glob(self::raiz() . '/includes/*.php') ?: []);
    }

    public function test_la_url_lleva_la_fecha_de_modificacion_del_archivo(): void
    {
        $url = asset('assets/css/imperio.css');

        $this->assertMatchesRegularExpression('#^assets/css/imperio\.css\?v=\d+$#', $url);
        $this->assertSame('assets/css/imperio.css?v=' . filemtime(self::raiz() . '/assets/css/imperio.css'), $url);
    }

    public function test_si_el_archivo_cambia_la_url_cambia(): void
    {
        $ruta = self::raiz() . '/assets/js/__prueba_asset.js';
        file_put_contents($ruta, '// a');
        try {
            touch($ruta, 1700000000);
            $antes = asset('assets/js/__prueba_asset.js');
            touch($ruta, 1700000123);
            clearstatcache();
            $despues = asset('assets/js/__prueba_asset.js');
        } finally {
            @unlink($ruta);
        }

        $this->assertSame('assets/js/__prueba_asset.js?v=1700000000', $antes);
        $this->assertSame('assets/js/__prueba_asset.js?v=1700000123', $despues);
    }

    public function test_un_archivo_inexistente_no_rompe_la_pagina(): void
    {
        $this->assertSame('assets/js/no_existe.js?v=0', asset('assets/js/no_existe.js'));
    }

    public function test_ninguna_pagina_referencia_css_o_js_sin_asset(): void
    {
        foreach (self::paginas() as $pagina) {
            if (basename($pagina) === 'assets.php') {
                continue;
            }
            $this->assertDoesNotMatchRegularExpression(
                '#(?:href|src)="assets/(?:css|js|vendor)/#',
                (string)file_get_contents($pagina),
                basename($pagina) . ' referencia un CSS/JS directo: usá <?= asset(\'assets/...\') ?> para que el navegador no use una versión vieja'
            );
        }
    }

    public function test_todo_asset_usado_en_las_paginas_existe(): void
    {
        $usados = 0;
        foreach (self::paginas() as $pagina) {
            preg_match_all("#asset\('(assets/[^']+)'\)#", (string)file_get_contents($pagina), $m);
            foreach ($m[1] as $ruta) {
                $usados++;
                $this->assertFileExists(self::raiz() . '/' . $ruta, basename($pagina) . " usa $ruta, que no existe");
            }
        }
        $this->assertGreaterThan(60, $usados);
    }
}
