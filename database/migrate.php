<?php
declare(strict_types=1);

/**
 * CLI de migração — Ambiente Seguro
 *
 * Uso (desenvolvimento):
 *   $env:DB_NAME = "ambiente_seguro_dev_v2"
 *   D:\XAMPP\php\php.exe database/migrate.php
 *
 * Segurança:
 *  - Exige DB_NAME explícito (não usa "ambiente_seguro" como fallback silencioso).
 *  - Aborta ANTES de aplicar DDL se o banco tiver schema legado/incompatível.
 *  - Aborta em estado parcial de migration, sem tentar "consertar" automaticamente.
 *  - Nunca apaga/recrea bancos (sem DROP DATABASE/TABLE/TRUNCATE).
 */

require_once __DIR__ . '/../src/Config/Database.php';
require_once __DIR__ . '/MigrationRunner.php';

use AmbienteSeguro\Config\Database;
use AmbienteSeguro\Database\MigrationRunner;

Database::loadEnv();

$dbName = trim((string)(getenv('DB_NAME') ?: ''));

echo "=== Ambiente Seguro — Migração de banco ===\n";

if ($dbName === '') {
    fwrite(STDERR, "[ABORTADO] DB_NAME não definido no ambiente/.env.\n");
    fwrite(STDERR, "Defina explicitamente o banco de destino antes de migrar, por exemplo:\n");
    fwrite(STDERR, "  \$env:DB_NAME = \"ambiente_seguro_dev_v2\"\n");
    fwrite(STDERR, "  D:\\XAMPP\\php\\php.exe database/migrate.php\n");
    fwrite(STDERR, "Nunca aponte DB_NAME para o banco legado \"ambiente_seguro\".\n");
    exit(1);
}

if (!preg_match('/^[A-Za-z0-9_]+$/', $dbName)) {
    fwrite(STDERR, "[ABORTADO] DB_NAME inválido (use apenas letras, números e _).\n");
    exit(1);
}

echo "Banco alvo: `{$dbName}`\n";
if (strcasecmp($dbName, 'ambiente_seguro') === 0) {
    echo "[ATENÇÃO] Você apontou para `ambiente_seguro`, que pode ser o banco LEGADO.\n";
    echo "          Recomendado usar um banco novo, ex.: `ambiente_seguro_dev_v2`.\n";
}

try {
    // Conecta sem selecionar banco (permite criar/examinar antes de alterar).
    $serverPdo = Database::getConnection('');
    $runner    = new MigrationRunner($dbName, $serverPdo);

    $preflight = $runner->preflight();
    if ($preflight !== null) {
        fwrite(STDERR, "[ABORTADO] " . $preflight['message'] . "\n");
        if (!empty($preflight['details'])) {
            foreach ($preflight['details'] as $label => $values) {
                fwrite(STDERR, "  - {$label}: " . implode(', ', $values) . "\n");
            }
        }
        fwrite(STDERR, "Como proceder: crie um banco de desenvolvimento NOVO e aponte DB_NAME para ele:\n");
        fwrite(STDERR, "  CREATE DATABASE ambiente_seguro_dev_v2 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;\n");
        fwrite(STDERR, "  \$env:DB_NAME = \"ambiente_seguro_dev_v2\"\n");
        exit(1);
    }

    $result = $runner->migrate();
    foreach ($result['steps'] as $step) {
        echo "[OK] {$step}\n";
    }

    if ($result['ok'] === false) {
        fwrite(STDERR, "[ERRO NA MIGRAÇÃO] ({$result['reason']}) {$result['message']}\n");
        exit(1);
    }

    echo $result['message'] . "\n";

    $tables = MigrationRunner::listTables($serverPdo, $dbName);
    echo 'Tabelas (' . count($tables) . '): ' . implode(', ', $tables) . "\n";
    echo "=== Migração concluída. Nenhum banco legado foi alterado. ===\n";
} catch (Throwable $e) {
    fwrite(STDERR, "[ERRO NA MIGRAÇÃO] " . $e->getMessage() . "\n");
    exit(1);
}
