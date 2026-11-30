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
