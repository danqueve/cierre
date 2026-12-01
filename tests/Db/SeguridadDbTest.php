<?php

declare(strict_types=1);

namespace Tests\Db;

use PHPUnit\Framework\TestCase;

/**
 * Eventos de seguridad en la auditoría (esquema 002) y límite de intentos de ingreso (esquema 001),
 * sobre la base local dentro de una transacción que se revierte.
 */
final class SeguridadDbTest extends TestCase
{
    // setUp/tearDown del trait abren y revierten la transacción: si la clase define los suyos hay que llamarlos con el alias
    use ConexionDb {
        setUp as private abrirTransaccion;
        tearDown as private revertirTransaccion;
    }

    private array $servidorAnterior = [];

    public static function setUpBeforeClass(): void
    {
        self::conectarOSaltar(2);
    }

    protected function setUp(): void
    {
        $this->abrirTransaccion();
        $this->servidorAnterior = $_SERVER;
        $_SERVER['REMOTE_ADDR'] = '203.0.113.' . random_int(1, 254);   // rango reservado para documentación
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->servidorAnterior;
        $this->revertirTransaccion();
    }

    private function ultimoEvento(string $accion): array
    {
        $st = self::$pdo->prepare('SELECT * FROM auditoria WHERE accion = ? ORDER BY id DESC LIMIT 1');
        $st->execute([$accion]);
        $fila = $st->fetch();
        $this->assertIsArray($fila, "No quedó registrado el evento $accion");
        return $fila;
    }

    public function test_auditar_toma_a_quien_actua_de_la_sesion(): void
    {
        $this->iniciarSesion('admin');
        auditar(self::$pdo, 'prueba_sesion', 'usuario', 123, null, ['dato' => 'x']);

        $fila = $this->ultimoEvento('prueba_sesion');
        $this->assertSame(self::$usuarioId, (int)$fila['usuario_id']);
        $this->assertSame('phpunit', $fila['usuario_nombre']);
        $this->assertSame($_SERVER['REMOTE_ADDR'], $fila['ip']);
    }

    public function test_auditar_usa_el_actor_indicado_cuando_todavia_no_hay_sesion(): void
    {
        $_SESSION = [];
        auditar(self::$pdo, 'prueba_actor', 'usuario', 5, null, null, null, ['id' => 77, 'nombre' => 'pepe']);

        $fila = $this->ultimoEvento('prueba_actor');
        $this->assertSame(77, (int)$fila['usuario_id']);
        $this->assertSame('pepe', $fila['usuario_nombre']);
    }

    public function test_el_evento_de_ingreso_queda_a_nombre_de_quien_entro(): void
    {
        $this->iniciarSesion('supervisor');
        auditar_evento(self::$pdo, 'login_ok', self::$usuarioId);

        $fila = $this->ultimoEvento('login_ok');
        $this->assertSame('usuario', $fila['entidad']);
        $this->assertSame(self::$usuarioId, (int)$fila['entidad_id']);
        $this->assertSame(self::$usuarioId, (int)$fila['usuario_id']);
        $this->assertNull($fila['antes']);
        $this->assertNull($fila['despues']);
    }

    public function test_el_evento_de_bloqueo_guarda_el_usuario_intentado_sin_actor(): void
    {
        $_SESSION = [];
        auditar_evento(self::$pdo, 'login_bloqueo', null, ['usuario_intentado' => 'alguien', 'minutos' => LOGIN_VENTANA_MIN]);

        $fila = $this->ultimoEvento('login_bloqueo');
        $this->assertNull($fila['usuario_id']);
        $this->assertNull($fila['usuario_nombre'], 'el nombre tipeado en el formulario no se hace pasar por un usuario');
        $this->assertNull($fila['entidad_id']);
        $detalle = json_decode((string)$fila['despues'], true);
        $this->assertSame('alguien', $detalle['usuario_intentado']);
        $this->assertSame(LOGIN_VENTANA_MIN, $detalle['minutos']);
    }

    public function test_si_la_auditoria_falla_el_ingreso_sigue_y_se_avisa_en_el_log(): void
    {
        $this->iniciarSesion('admin');
        $log = tempnam(sys_get_temp_dir(), 'cierres_log_');
        $anterior = ini_set('error_log', $log);
        try {
            // Un id fuera de rango hace fallar el INSERT (la conexión de pruebas trabaja en modo estricto, como la aplicación)
            auditar_evento(self::$pdo, 'login_ok', 99999999999);
        } finally {
            ini_set('error_log', (string)$anterior);
        }
        $contenido = (string)file_get_contents($log);
        @unlink($log);

        $this->assertStringContainsString('No se pudo registrar el evento de seguridad login_ok', $contenido);
        $this->assertTrue(self::$pdo->inTransaction(), 'el fallo no debe cortar la transacción de la prueba');
    }

    public function test_los_eventos_de_usuarios_nunca_incluyen_contrasenas_ni_hashes(): void
    {
        $this->iniciarSesion('admin');
        // Lo mismo que registra crear_usuario.php al resetear una contraseña
        auditar(self::$pdo, 'resetear_password', 'usuario', 9, null, ['username' => 'x', 'debe_cambiar_password' => true]);
        $fila = $this->ultimoEvento('resetear_password');
        $this->assertDoesNotMatchRegularExpression('/password"\s*:\s*"/i', (string)$fila['despues']);
        $this->assertStringNotContainsString('$2y$', (string)$fila['despues']);
    }

    // ── Límite de intentos ───────────────────────────────────────────────────

    private function fallar(string $usuario, int $veces): void
    {
        for ($i = 0; $i < $veces; $i++) {
            login_registrar(self::$pdo, $usuario, false);
        }
    }

    public function test_el_usuario_se_bloquea_al_llegar_al_limite_de_fallos(): void
    {
        $u = '__phpunit_' . bin2hex(random_bytes(4));
        $this->fallar($u, LOGIN_MAX_USUARIO - 1);
        $this->assertFalse(login_bloqueado(self::$pdo, $u), 'un intento antes del límite todavía puede entrar');
        $this->fallar($u, 1);
        $this->assertTrue(login_bloqueado(self::$pdo, $u), 'el último fallo permitido dispara el bloqueo');
    }

    public function test_un_ingreso_correcto_borra_los_fallos_del_usuario(): void
    {
        $u = '__phpunit_' . bin2hex(random_bytes(4));
        $this->fallar($u, LOGIN_MAX_USUARIO - 1);
        login_registrar(self::$pdo, $u, true);
        $this->fallar($u, 1);
        $this->assertFalse(login_bloqueado(self::$pdo, $u));
    }

    public function test_los_fallos_de_un_usuario_no_bloquean_a_otro(): void
    {
        $a = '__phpunit_a_' . bin2hex(random_bytes(3));
        $b = '__phpunit_b_' . bin2hex(random_bytes(3));
        $this->fallar($a, LOGIN_MAX_USUARIO);
        $this->assertTrue(login_bloqueado(self::$pdo, $a));
        $this->assertFalse(login_bloqueado(self::$pdo, $b));
    }

    public function test_una_misma_ip_se_bloquea_aunque_cambie_de_usuario(): void
    {
        for ($i = 0; $i < LOGIN_MAX_IP; $i++) {
            login_registrar(self::$pdo, '__phpunit_ip_' . $i, false);
        }
        $this->assertTrue(login_bloqueado(self::$pdo, '__phpunit_usuario_nuevo'));
    }
}
