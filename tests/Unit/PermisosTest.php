<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Matriz de permisos (includes/auth.php). La tabla de expectativas está escrita a mano, aparte de la constante:
 * si alguien cambia PERMISOS sin querer, esta prueba falla.
 */
final class PermisosTest extends TestCase
{
    private array $sesionAnterior = [];

    protected function setUp(): void
    {
        $this->sesionAnterior = $_SESSION ?? [];
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->sesionAnterior;
    }

    /** acción => [admin, supervisor, consulta] */
    public static function matriz(): array
    {
        return [
            'ver liquidaciones de cobradores' => ['liquidaciones.ver',     true,  true,  true],
            'ver jornales'                    => ['jornales.ver',          true,  true,  false],
            'cargar'                          => ['cargar',                true,  true,  false],
            'reportes'                        => ['reportes.ver',          true,  true,  false],
            'registrar rendición'             => ['rendiciones.registrar', true,  true,  false],
            'conciliar rendición'             => ['rendiciones.conciliar', true,  false, false],
            'anular y restaurar'              => ['cierres.anular',        true,  false, false],
            'cerrar y reabrir semanas'        => ['semanas.gestionar',     true,  false, false],
            'catálogos'                       => ['catalogos.gestionar',   true,  false, false],
            'usuarios'                        => ['usuarios.gestionar',    true,  false, false],
            'registro de cambios'             => ['auditoria.ver',         true,  false, false],
            'revisión de datos'               => ['datos.revisar',         true,  false, false],
            'avisos técnicos'                 => ['sistema.avisos',        true,  false, false],
            'ver asistencia'                  => ['asistencia.ver',        true,  true,  false],
            'corregir asistencia'             => ['asistencia.gestionar',  true,  false, false],
        ];
    }

    /** @dataProvider matriz */
    public function test_cada_rol_puede_solo_lo_que_le_corresponde(string $accion, bool $admin, bool $supervisor, bool $consulta): void
    {
        $this->assertSame($admin, rol_puede('admin', $accion), "admin / $accion");
        $this->assertSame($supervisor, rol_puede('supervisor', $accion), "supervisor / $accion");
        $this->assertSame($consulta, rol_puede('consulta', $accion), "consulta / $accion");
    }

    public function test_la_tabla_de_expectativas_cubre_todas_las_acciones(): void
    {
        $esperadas = array_map(static fn (array $f): string => $f[0], array_values(self::matriz()));
        $this->assertEqualsCanonicalizing(array_keys(PERMISOS), $esperadas);
    }

    public function test_una_accion_desconocida_o_un_rol_desconocido_nunca_se_permite(): void
    {
        $this->assertFalse(rol_puede('admin', 'accion.inexistente'));
        $this->assertFalse(rol_puede('invitado', 'liquidaciones.ver'));
        $this->assertFalse(rol_puede('', 'liquidaciones.ver'));
        $this->assertFalse(rol_puede('ADMIN', 'cargar'), 'los roles se comparan exactos');
    }

    public function test_sin_sesion_no_se_puede_nada(): void
    {
        $_SESSION = ['role' => 'admin'];   // el rol solo no alcanza: falta el usuario
        $this->assertFalse(puede('cargar'));
        $_SESSION = [];
        $this->assertFalse(puede('liquidaciones.ver'));
    }

    public function test_con_sesion_puede_responde_segun_el_rol(): void
    {
        $_SESSION = ['user_id' => 1, 'role' => 'supervisor'];
        $this->assertTrue(puede('cargar'));
        $this->assertFalse(puede('semanas.gestionar'));
    }

    // ── Cada pantalla declara su permiso ─────────────────────────────────────

    /** @return list<string> páginas PHP de la raíz del proyecto */
    private static function paginasDeLaRaiz(): array
    {
        $paginas = array_map('basename', glob(__DIR__ . '/../../*.php') ?: []);
        sort($paginas);
        return $paginas;
    }

    public function test_toda_pantalla_de_la_raiz_esta_declarada(): void
    {
        $declaradas = array_merge(array_keys(PERMISO_PAGINA), PAGINAS_LIBRES);
        $sinDeclarar = array_values(array_diff(self::paginasDeLaRaiz(), $declaradas));
        $this->assertSame([], $sinDeclarar, 'Pantallas sin permiso declarado (se negarían a todos): ' . implode(', ', $sinDeclarar));
    }

    public function test_no_quedan_pantallas_declaradas_que_ya_no_existen(): void
    {
        $existentes = self::paginasDeLaRaiz();
        $sobrantes = array_values(array_diff(array_merge(array_keys(PERMISO_PAGINA), PAGINAS_LIBRES), $existentes));
        $this->assertSame([], $sobrantes);
    }

    public function test_los_permisos_de_las_pantallas_existen_en_la_matriz(): void
    {
        foreach (PERMISO_PAGINA as $pagina => $accion) {
            $this->assertArrayHasKey($accion, PERMISOS, "$pagina usa un permiso que no existe: $accion");
        }
    }

    public function test_una_pantalla_no_es_libre_y_a_la_vez_exige_permiso(): void
    {
        $this->assertSame([], array_values(array_intersect(PAGINAS_LIBRES, array_keys(PERMISO_PAGINA))));
    }

    public function test_cada_pantalla_exige_en_su_codigo_el_mismo_permiso_que_la_matriz(): void
    {
        foreach (PERMISO_PAGINA as $pagina => $accion) {
            $codigo = (string)file_get_contents(__DIR__ . '/../../' . $pagina);
            $directo = str_contains($codigo, "requiere_permiso('$accion')");
            // eliminar_cierre.php solo reutiliza anular_cierre.php
            $reutiliza = false;
            if (preg_match("#require(?:_once)?\s+__DIR__\s*\.\s*'/([a-z_]+\.php)'#", $codigo, $m)) {
                $reutiliza = (PERMISO_PAGINA[$m[1]] ?? null) === $accion;
            }
            $this->assertTrue($directo || $reutiliza, "$pagina no llama a requiere_permiso('$accion')");
        }
    }

    public function test_las_pantallas_libres_no_dan_acceso_a_datos(): void
    {
        // Solo el ingreso, la salida y el cambio de la propia contraseña: nada de datos del negocio
        $this->assertEqualsCanonicalizing(['index.php', 'logout.php', 'cambiar_password.php'], PAGINAS_LIBRES);
    }

    // ── Uso de puede() y requiere_permiso() en el código ─────────────────────

    public function test_toda_accion_usada_en_el_codigo_existe_en_la_matriz(): void
    {
        $archivos = array_merge(glob(__DIR__ . '/../../*.php') ?: [], glob(__DIR__ . '/../../includes/*.php') ?: []);
        $this->assertNotEmpty($archivos);
        foreach ($archivos as $archivo) {
            $codigo = (string)file_get_contents($archivo);
            preg_match_all("#\b(?:puede|requiere_permiso|rol_puede)\(\s*(?:'[a-z]+'\s*,\s*)?'([a-z_.]+)'#", $codigo, $m);
            foreach ($m[1] as $accion) {
                $this->assertArrayHasKey($accion, PERMISOS, basename($archivo) . " usa una acción que no existe: $accion");
            }
        }
    }

    public function test_ninguna_accion_de_la_matriz_queda_sin_uso(): void
    {
        $usadas = array_values(PERMISO_PAGINA);
        foreach (array_merge(glob(__DIR__ . '/../../*.php') ?: [], glob(__DIR__ . '/../../includes/*.php') ?: []) as $archivo) {
            if (basename($archivo) === 'auth.php') {
                continue;
            }
            preg_match_all("#\bpuede\(\s*'([a-z_.]+)'#", (string)file_get_contents($archivo), $m);
            $usadas = array_merge($usadas, $m[1]);
        }
        $this->assertSame([], array_values(array_diff(array_keys(PERMISOS), $usadas)), 'Acciones de la matriz que nadie usa');
    }

    public function test_el_codigo_no_compara_roles_a_mano(): void
    {
        $permitidos = ['auth.php', 'ConexionDb.php'];
        $archivos = array_merge(glob(__DIR__ . '/../../*.php') ?: [], glob(__DIR__ . '/../../includes/*.php') ?: []);
        foreach ($archivos as $archivo) {
            if (in_array(basename($archivo), $permitidos, true)) {
                continue;
            }
            $codigo = (string)file_get_contents($archivo);
            $this->assertDoesNotMatchRegularExpression(
                "#\\\$_SESSION\['role'\]\s*(?:\?\?\s*'[^']*'\s*)?(?:===|!==|==)\s*'#",
                $codigo,
                basename($archivo) . ' compara el rol a mano: usá puede() / requiere_permiso()'
            );
            $this->assertDoesNotMatchRegularExpression("#in_array\(\s*\\\$_SESSION\['role'\]#", $codigo, basename($archivo) . ' compara el rol a mano');
        }
    }

    public function test_no_queda_ninguna_comprobacion_de_rol_por_nombre_de_funcion(): void
    {
        $archivos = array_merge(glob(__DIR__ . '/../../*.php') ?: [], glob(__DIR__ . '/../../includes/*.php') ?: []);
        foreach ($archivos as $archivo) {
            $this->assertStringNotContainsString('es_consulta(', (string)file_get_contents($archivo), basename($archivo) . ' usa es_consulta(): preguntá con puede()');
        }
    }

    // ── Inicio de cada rol ───────────────────────────────────────────────────

    /** @dataProvider roles */
    public function test_la_pantalla_de_inicio_de_cada_rol_le_esta_permitida(string $rol): void
    {
        $_SESSION = ['user_id' => 1, 'role' => $rol];
        $inicio = pagina_inicio();
        $accion = PERMISO_PAGINA[$inicio] ?? null;
        $this->assertNotNull($accion, "$inicio no tiene permiso declarado");
        $this->assertTrue(puede($accion), "$rol no puede abrir su propia pantalla de inicio ($inicio): se redirigiría en círculos");
    }

    public static function roles(): array
    {
        return ['admin' => ['admin'], 'supervisor' => ['supervisor'], 'consulta' => ['consulta']];
    }

    public function test_el_usuario_de_consulta_solo_abre_el_historial_de_liquidaciones(): void
    {
        $abiertas = array_keys(array_filter(PERMISO_PAGINA, static fn (string $a): bool => rol_puede('consulta', $a)));
        sort($abiertas);
        $this->assertSame(['historial.php', 'ver_cierre.php'], $abiertas);
    }

    public function test_el_supervisor_no_abre_ninguna_pantalla_de_administracion(): void
    {
        $abiertas = array_keys(array_filter(PERMISO_PAGINA, static fn (string $a): bool => rol_puede('supervisor', $a)));
        foreach (['anular_cierre.php', 'eliminar_cierre.php', 'restaurar_cierre.php', 'semanas.php', 'catalogos.php', 'crear_usuario.php', 'registro_cambios.php', 'revision_datos.php', 'asistencia_ajustes.php'] as $pagina) {
            $this->assertNotContains($pagina, $abiertas, "el supervisor no debería abrir $pagina");
        }
    }
}
