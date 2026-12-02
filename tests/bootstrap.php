<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Config/Database.php';

use AmbienteSeguro\Config\Database;

/**
 * Remove dados voláteis do banco de teste isolado (nome termina em '_test').
 * Não executa DROP/TRUNCATE: apenas DELETE em tabelas conhecidas, com FKs desativadas.
 * Nunca é chamada sobre um banco que não seja o isolado de teste.
 */
function clearTestVolatileData(PDO $pdo): void {
    $tables = ['weather_cache', 'ai_usage_quota', 'bulletins', 'occurrences', 'risk_assessments', 'telemetry', 'audit_logs', 'rate_limits', 'users'];
    $check  = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND TABLE_TYPE = 'BASE TABLE'");
    $pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
    foreach ($tables as $t) {
        $check->execute([':t' => $t]);
        if ((int)$check->fetchColumn() > 0) {
            $pdo->exec("DELETE FROM `{$t}`");
        }
    }
    $pdo->exec("SET FOREIGN_KEY_CHECKS = 1");
}

function initIsolatedTestDb(): PDO {
    $testDbName = 'ambiente_seguro_test';
    putenv("DB_NAME={$testDbName}");
    $_ENV['DB_NAME'] = $testDbName;

    Database::loadEnv();

    $activeDb = getenv('DB_NAME') ?: '';
    if (!str_ends_with($activeDb, '_test')) {
        fwrite(STDERR, "[ABORTADO] DB_NAME de teste inválido ('{$activeDb}'). Deve terminar com '_test'.\n");
        exit(1);
    }

    // Garante que o banco de teste isolado exista (nunca apaga/recria banco real).
    $serverPdo = Database::getConnection('');
    $serverPdo->exec("CREATE DATABASE IF NOT EXISTS `{$testDbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    $pdo = Database::getConnection($testDbName);

    // Antes de reaproveitar o schema, limpa dados voláteis para evitar colisões em
    // índices únicos (ex.: unique_users_email) em um banco de teste reaproveitado.
    clearTestVolatileData($pdo);

    // Aplica schema base + migrations versionadas (idempotentes) + seed, de forma
    // aditiva. Nenhum DROP/TRUNCATE: o schema apenas converge para o estado atual.
    foreach (['schema.sql', 'migrate_v2.sql', 'migrate_v3.sql', 'migrate_v4.sql', 'migrate_v5.sql', 'migrate_v6.sql', 'migrate_v7.sql', 'seed.sql'] as $file) {
        $pdo->exec((string)file_get_contents(__DIR__ . '/../database/' . $file));
    }

    // Garante coluna role atualizada caso o schema de teste já existisse
    $colInfo = $pdo->query("SHOW COLUMNS FROM `users` LIKE 'role'")->fetch(PDO::FETCH_ASSOC);
    if ($colInfo && !str_contains((string)$colInfo['Type'], "'responsible'")) {
        $pdo->exec("ALTER TABLE `users` MODIFY COLUMN `role` ENUM('viewer', 'responsible', 'operator', 'approver', 'publisher') NOT NULL");
        $pdo->exec("UPDATE `users` SET `role` = 'responsible' WHERE `role` IN ('operator', 'approver', 'publisher')");
        $pdo->exec("ALTER TABLE `users` MODIFY COLUMN `role` ENUM('viewer', 'responsible') NOT NULL");
    }

    // Garante a estrutura mínima exigida pelos testes de autenticação por e-mail.
    // Idempotente (MariaDB 10.4+ suporta IF NOT EXISTS) e sem tocar em dados.
    $pdo->exec("ALTER TABLE `users`
        ADD COLUMN IF NOT EXISTS `email` VARCHAR(254) NOT NULL DEFAULT '' AFTER `username`,
        ADD COLUMN IF NOT EXISTS `email_verified` TINYINT(1) NOT NULL DEFAULT 0 AFTER `email`,
        ADD COLUMN IF NOT EXISTS `email_verification_token` VARCHAR(64) NULL,
        ADD COLUMN IF NOT EXISTS `email_verification_expires` DATETIME NULL,
        ADD COLUMN IF NOT EXISTS `password_reset_token` VARCHAR(64) NULL,
        ADD COLUMN IF NOT EXISTS `password_reset_expires` DATETIME NULL");
    $pdo->exec("CREATE TABLE IF NOT EXISTS `rate_limits` (
        `key_hash` VARCHAR(64) NOT NULL PRIMARY KEY,
        `hits` INT NOT NULL DEFAULT 1,
        `window_start` DATETIME NOT NULL,
        `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // Limpa estado volátil somente no banco de teste isolado
    clearTestVolatileData($pdo);

    // Cria fixtures de usuários exclusivas do banco de teste (não existem no seed de produção).
    // Login é feito por e-mail; `username` permanece apenas como identificador interno.
    $testPassHash = password_hash('TestPass#2026!', PASSWORD_BCRYPT);
    $stmt = $pdo->prepare("
        INSERT INTO users (username, email, email_verified, password_hash, role, is_active)
        VALUES (:u, :e, 1, :h, :r, 1)
    ");
    $stmt->execute([':u' => 'test_responsible', ':e' => 'responsible@test.local', ':h' => $testPassHash, ':r' => 'responsible']);
    $stmt->execute([':u' => 'test_viewer', ':e' => 'viewer@test.local', ':h' => $testPassHash, ':r' => 'viewer']);

    return $pdo;
}

function getTestEnv(array $overrides = []): array {
    $env = [
        'DB_HOST' => getenv('DB_HOST') ?: '127.0.0.1',
        'DB_PORT' => getenv('DB_PORT') ?: '3306',
        'DB_NAME' => 'ambiente_seguro_test',
        'DB_USER' => getenv('DB_USER') ?: 'root',
        'DB_PASS' => getenv('DB_PASS') ?: '',
        'INTERNAL_API_SECRET' => getenv('INTERNAL_API_SECRET') ?: 'sec_demo_matao_2026_ambienteseguro_key',
        'AI_API_KEY' => 'dummy_mock_key',
        'SIMULATOR_ENABLED' => 'false',
        'SystemRoot' => getenv('SystemRoot') ?: 'C:\\Windows',
        'PATH' => getenv('PATH') ?: '',
        'TEMP' => getenv('TEMP') ?: 'C:\\Windows\\Temp',
    ];
    return array_merge($env, $overrides);
}
