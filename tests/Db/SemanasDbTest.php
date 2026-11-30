<?php

declare(strict_types=1);

namespace Tests\Db;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Cierre y reapertura de semanas sobre la base real (esquema 006), dentro de una transacción que se revierte.
 */
final class SemanasDbTest extends TestCase
{
    use ConexionDb;

    public static function setUpBeforeClass(): void
    {
        self::conectarOSaltar(ESQUEMA_SEMANAS_CERRADAS);
    }

    public function test_una_semana_cerrada_no_admite_cambios_y_solo_se_reabre_con_motivo(): void
    {
        $this->iniciarSesion('admin');
        $lunes = $this->lunesDePrueba();
        self::$pdo->prepare("INSERT INTO semanas_estado (fecha_inicio, estado, cerrada_por, cerrada_en, version) VALUES (?, 'cerrada', ?, NOW(), 1)")
            ->execute([$lunes, self::$usuarioId]);

        try {
            exigir_semana_abierta(self::$pdo, sumar_dias($lunes, 3));   // cualquier día de la semana
            $this->fail('Una semana cerrada no debería admitir cambios.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('cerrada', $e->getMessage());
        }

        try {
            reabrir_semana(self::$pdo, $lunes, 1, 'corregir');
            $this->fail('El motivo corto debería rechazarse.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('10 y 255', $e->getMessage());
        }
        $this->assertTrue(semana_esta_cerrada(self::$pdo, $lunes), 'sigue cerrada');

        reabrir_semana(self::$pdo, $lunes, 1, 'Corrección de un horario cargado por error');
        $this->assertFalse(semana_esta_cerrada(self::$pdo, $lunes));
        exigir_semana_abierta(self::$pdo, $lunes);   // ya no lanza

        $auditoria = self::$pdo->query("SELECT accion FROM auditoria WHERE accion = 'reabrir_semana' ORDER BY id DESC LIMIT 1")->fetchColumn();
        $this->assertSame('reabrir_semana', $auditoria);
    }

    public function test_reabrir_con_una_version_vieja_se_rechaza(): void
    {
        $this->iniciarSesion('admin');
        $lunes = $this->lunesDePrueba();
        self::$pdo->prepare("INSERT INTO semanas_estado (fecha_inicio, estado, cerrada_por, cerrada_en, version) VALUES (?, 'cerrada', ?, NOW(), 1)")
            ->execute([$lunes, self::$usuarioId]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('cambió');
        reabrir_semana(self::$pdo, $lunes, 0, 'Motivo válido de prueba');
    }

    public function test_no_se_puede_cerrar_una_semana_que_todavia_no_termino(): void
    {
        $this->iniciarSesion('admin');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No se puede cerrar');
        cerrar_semana(self::$pdo, $this->lunesDePrueba(), 0);
    }
}
