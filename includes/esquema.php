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
 * Números de las migraciones anotadas en schema_migraciones ([] si la tabla no existe).
 *
 * @return list<int>
 */
function migraciones_aplicadas(PDO $pdo): array
{
    static $aplicadas = null;
    if ($aplicadas === null) {
        try {
            $aplicadas = array_map('intval', $pdo->query('SELECT version FROM schema_migraciones')->fetchAll(PDO::FETCH_COLUMN));
        } catch (PDOException $e) {
            $aplicadas = [];
        }
    }
    return $aplicadas;
}

/**
 * ¿Está aplicada ESA migración? Las funciones que dependen de una tabla preguntan por la suya y no por la versión más
 * alta: si alguien saltea una (pasó: se corrió la 007 sin la 006) la más alta miente y la pantalla fallaba.
 */
function migracion_aplicada(PDO $pdo, int $numero): bool
{
    return in_array($numero, migraciones_aplicadas($pdo), true);
}

/**
 * Pura: las migraciones de 000 a $hasta que no figuran como aplicadas.
 *
 * @param list<int> $aplicadas
 * @return list<int>
 */
function migraciones_faltantes(array $aplicadas, int $hasta): array
{
    return array_values(array_diff(range(0, $hasta), $aplicadas));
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
