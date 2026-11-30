<?php

declare(strict_types=1);

function esquema_version(PDO $pdo): int
{
    static $version = null;
    if ($version === null) {
        try {
            $version = (int)$pdo->query('SELECT MAX(version) FROM schema_migraciones')->fetchColumn();
        } catch (PDOException $e) {
            $version = 0;
        }
    }
    return $version;
}

/**
 * Fragmento SQL que filtra los cierres de un tipo ('cobranza' o 'jornal') que estén vigentes (no anulados).
 * Es el único lugar donde se decide qué es una cobranza y qué es un jornal. Antes de la migración 004
 * se deduce de valor_hora (> 0 = jornal), como se hizo siempre.
 */
function sql_tipo(PDO $pdo, string $tipo, string $alias = 'c'): string
{
    $a = $alias === '' ? '' : $alias . '.';
    if (esquema_version($pdo) >= 4) {
        return $a . 'tipo = ' . $pdo->quote($tipo === 'jornal' ? 'jornal' : 'cobranza') . ' AND ' . $a . 'vigente = 1';
    }
    return $tipo === 'jornal' ? "IFNULL({$a}valor_hora, 0) > 0" : "IFNULL({$a}valor_hora, 0) = 0";
}
