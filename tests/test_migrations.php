<?php
declare(strict_types=1);

/**
 * Testes de MIGRAÇÃO (banco de teste isolado, descartável).
 *
 * Cobre a matriz exigida pelo roteiro:
 *  - instalação em banco vazio;
 *  - segunda execução da migration (idempotência);
 *  - banco legado/incompatível detectado e rejeitado ANTES de qualquer alteração;
 *  - estado parcial detectado sem tentativa de correção destrutiva;
 *  - tipos e índices das colunas da chave estrangeira `stations` compatíveis.
 *
 * Segurança: cria APENAS bancos novos com prefixo `ambiente_seguro_test_mig_`.
 * NÃO executa DROP DATABASE/TABLE/TRUNCATE nem toca em `ambiente_seguro`.
 */

require_once __DIR__ . '/../src/Config/Database.php';
require_once __DIR__ . '/../database/MigrationRunner.php';

use AmbienteSeguro\Config\Database;
use AmbienteSeguro\Database\MigrationRunner;

$passed = 0;
$failed = 0;

function assertEq($actual, $expected, string $label): void {
    global $passed, $failed;
    if ($actual === $expected) {
        $passed++;
    } else {
        $failed++;
        echo "[FAIL] {$label}: esperado " . var_export($expected, true) . ", obtido " . var_export($actual, true) . "\n";
    }
}

function assertTrue(bool $cond, string $label): void {
    assertEq($cond, true, $label);
}

Database::loadEnv();
$serverPdo = Database::getConnection('');

$suffix = gmdate('YmdHis') . '_' . random_int(1000, 9999);
$prefix = "ambiente_seguro_test_mig_{$suffix}";

$createdDbs = [];

function makeDb(PDO $serverPdo, string $dbName, array &$createdDbs): void {
    $serverPdo->exec("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $createdDbs[] = $dbName;
}

function columnType(PDO $serverPdo, string $db, string $table, string $column): ?string {
    $stmt = $serverPdo->prepare("SELECT COLUMN_TYPE FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = :db AND TABLE_NAME = :t AND COLUMN_NAME = :c LIMIT 1");
    $stmt->execute([':db' => $db, ':t' => $table, ':c' => $column]);
    $v = $stmt->fetchColumn();
    return $v === false ? null : (string)$v;
}

function isPrimaryKey(PDO $serverPdo, string $db, string $table, string $column): bool {
    $stmt = $serverPdo->prepare("SELECT COUNT(*) FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = :db AND TABLE_NAME = :t AND COLUMN_NAME = :c AND INDEX_NAME = 'PRIMARY'");
    $stmt->execute([':db' => $db, ':t' => $table, ':c' => $column]);
    return (int)$stmt->fetchColumn() > 0;
}

function hasIndexOn(PDO $serverPdo, string $db, string $table, string $column): bool {
    $stmt = $serverPdo->prepare("SELECT COUNT(*) FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = :db AND TABLE_NAME = :t AND COLUMN_NAME = :c");
    $stmt->execute([':db' => $db, ':t' => $table, ':c' => $column]);
    return (int)$stmt->fetchColumn() > 0;
}

echo "====================================================\n";
echo "   TESTES DE MIGRAÇÃO (bancos: {$prefix}_*)\n";
echo "====================================================\n\n";

try {
    // =====================================================================
    // 1. Instalação em banco vazio
    // =====================================================================
    $dbEmpty = $prefix . '_empty';
    $runner  = new MigrationRunner($dbEmpty, $serverPdo);
    $res1    = $runner->migrate();
    if (MigrationRunner::databaseExists($serverPdo, $dbEmpty) && !in_array($dbEmpty, $createdDbs, true)) {
        $createdDbs[] = $dbEmpty;
    }
    assertEq($res1['ok'], true, '1a. Migração em banco vazio conclui com sucesso');

    $insp = MigrationRunner::inspect($serverPdo, $dbEmpty);
    assertTrue(in_array('stations', $insp['tables'], true), '1b. Tabela stations criada');
    assertTrue(in_array('users', $insp['tables'], true), '1c. Tabela users criada');
    assertEq($insp['fkProblems'], [], '1d. Nenhuma coluna de chave estrangeira incompatível');

    $dbPdoEmpty = Database::getConnection($dbEmpty);
    $hasEmail = (int)$dbPdoEmpty->query("SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'email'")->fetchColumn() > 0;
    assertTrue($hasEmail, '1e. Coluna users.email existe após v2');
    $hasVerExpires = (int)$dbPdoEmpty->query("SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'email_verification_expires'")->fetchColumn() > 0;
    assertTrue($hasVerExpires, '1f. Coluna users.email_verification_expires existe após v3');

    $appliedVersions = $dbPdoEmpty->query("SELECT version FROM schema_migrations ORDER BY version")->fetchAll(PDO::FETCH_COLUMN);
    assertTrue(in_array('v2', $appliedVersions, true) && in_array('v3', $appliedVersions, true),
        '1g. schema_migrations registra v2 e v3');

    // =====================================================================
    // 2. Segunda execução (idempotência)
    // =====================================================================
    $runner2 = new MigrationRunner($dbEmpty, $serverPdo);
    $res2    = $runner2->migrate();
    assertEq($res2['ok'], true, '2a. Segunda execução conclui com sucesso (idempotente)');
    assertTrue(str_contains(implode(' | ', $res2['steps']), 'já aplicada'),
        '2b. Segunda execução reconhece migrations já aplicadas');

    // =====================================================================
    // 3. Tipos e índices das colunas da chave estrangeira
    // =====================================================================
    $fkColumns = [
        ['cities',   'id'],
        ['sectors',  'id'],
        ['sectors',  'city_id'],
        ['stations', 'id'],
        ['stations', 'sector_id'],
        ['sensors',  'id'],
        ['sensors',  'station_id'],
    ];
    foreach ($fkColumns as [$t, $c]) {
        assertEq(columnType($serverPdo, $dbEmpty, $t, $c), 'varchar(50)', "3. {$t}.{$c} é varchar(50)");
    }
    assertTrue(isPrimaryKey($serverPdo, $dbEmpty, 'cities', 'id'), '3b. cities.id é PRIMARY KEY (referenciável)');
    assertTrue(isPrimaryKey($serverPdo, $dbEmpty, 'sectors', 'id'), '3c. sectors.id é PRIMARY KEY (referenciável)');
    assertTrue(hasIndexOn($serverPdo, $dbEmpty, 'stations', 'sector_id'), '3d. stations.sector_id possui índice (FK)');

    // =====================================================================
    // 3b. Migration v7 — metadados do corpus (RAG) preservados no schema
    // =====================================================================
    assertEq(columnType($serverPdo, $dbEmpty, 'document_chunks', 'section'), 'varchar(255)',
        '3e. document_chunks.section é varchar(255) após v7 (comporta section_or_page do corpus)');
    foreach (['retrieved_at', 'content_basis', 'experimental_status', 'external_rights_status', 'external_rights_evidence'] as $c) {
        $has = (int)$dbPdoEmpty->query("SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'document_chunks' AND COLUMN_NAME = '{$c}'")->fetchColumn() > 0;
        assertTrue($has, "3f. document_chunks.{$c} existe após v7");
    }
    $appliedVersionsV7 = $dbPdoEmpty->query("SELECT version FROM schema_migrations ORDER BY version")->fetchAll(PDO::FETCH_COLUMN);
    assertTrue(in_array('v7', $appliedVersionsV7, true), '3g. schema_migrations registra v7');

    // =====================================================================
    // 4. Banco legado com tabela desconhecida -> rejeitado
    // =====================================================================
    $dbLegacy = $prefix . '_legacy';
    makeDb($serverPdo, $dbLegacy, $createdDbs);
    $legacyPdo = Database::getConnection($dbLegacy);
    $legacyPdo->exec("CREATE TABLE `legacy_urban_entities` (`id` INT PRIMARY KEY, `name` VARCHAR(50)) ENGINE=InnoDB");

    $pfLegacy = (new MigrationRunner($dbLegacy, $serverPdo))->preflight();
    assertTrue($pfLegacy !== null, '4a. Preflight detecta banco legado');
    assertEq($pfLegacy['reason'] ?? '', 'legacy_schema', '4b. Motivo: schema legado');

    $resLegacy = (new MigrationRunner($dbLegacy, $serverPdo))->migrate();
    assertEq($resLegacy['ok'], false, '4c. Migração é abortada em banco legado');
    $tablesStillThere = MigrationRunner::listTables($serverPdo, $dbLegacy);
    assertEq($tablesStillThere, ['legacy_urban_entities'], '4d. Nenhuma tabela do schema atual foi criada no banco legado');

    // =====================================================================
    // 5. Banco legado com FK incompatível (ids INT) -> rejeitado
    // =====================================================================
    $dbBadFk = $prefix . '_badfk';
    makeDb($serverPdo, $dbBadFk, $createdDbs);
    $badFkPdo = Database::getConnection($dbBadFk);
    $badFkPdo->exec("CREATE TABLE `cities` (`id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT, `name` VARCHAR(100), PRIMARY KEY (`id`)) ENGINE=InnoDB");
    $badFkPdo->exec("CREATE TABLE `sectors` (`id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT, `city_id` INT(10) UNSIGNED NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB");

    $pfBadFk = (new MigrationRunner($dbBadFk, $serverPdo))->preflight();
    assertTrue($pfBadFk !== null, '5a. Preflight detecta FK incompatível');
    assertEq($pfBadFk['reason'] ?? '', 'incompatible_foreign_key', '5b. Motivo: chave estrangeira incompatível');

    $resBadFk = (new MigrationRunner($dbBadFk, $serverPdo))->migrate();
    assertEq($resBadFk['ok'], false, '5c. Migração é abortada quando há FK incompatível');
    $badFkTables = MigrationRunner::listTables($serverPdo, $dbBadFk);
    assertTrue(!in_array('stations', $badFkTables, true), '5d. stations NÃO foi criada sobre schema incompatível');

    // =====================================================================
    // 6. Estado parcial -> detectado sem correção destrutiva
    // =====================================================================
    $dbPartial = $prefix . '_partial';
    makeDb($serverPdo, $dbPartial, $createdDbs);
    $partialPdo = Database::getConnection($dbPartial);
    $partialPdo->exec((string)file_get_contents(__DIR__ . '/../database/schema.sql'));
    $partialPdo->exec("CREATE TABLE `schema_migrations` (
        `version` VARCHAR(64) NOT NULL PRIMARY KEY,
        `checksum` VARCHAR(64) NOT NULL,
        `applied_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // Simula v2 "registrada" sem as colunas correspondentes (estado parcial)
    $partialPdo->exec("INSERT INTO schema_migrations (version, checksum) VALUES ('v2', 'checksum_simulado')");

    $pfPartial = (new MigrationRunner($dbPartial, $serverPdo))->preflight();
    assertEq($pfPartial, null, '6a. Preflight considera o banco parcial estruturalmente seguro para inspeção');

    $resPartial = (new MigrationRunner($dbPartial, $serverPdo))->migrate();
    assertEq($resPartial['ok'], false, '6b. Migração aborta em estado parcial');
    assertEq($resPartial['reason'] ?? '', 'partial_migration', '6c. Motivo: estado parcial (partial_migration)');
    $emailStillMissing = (int)$partialPdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'email'")->fetchColumn() === 0;
    assertTrue($emailStillMissing, '6d. Nenhuma DDL destrutiva tentou corrigir o estado parcial');
} catch (Throwable $e) {
    echo "[ERRO] " . $e->getMessage() . "\n";
    $failed++;
}

echo "\nBancos de teste de migração criados (NÃO removidos automaticamente):\n";
foreach ($createdDbs as $db) {
    echo "  - {$db}\n";
}
echo "(Remova manualmente quando desejar; nenhum banco legado/produção foi tocado.)\n";

echo "\n----------------------------------------------------\n";
echo "RESULTADO (migrations): {$passed} passaram, {$failed} falharam.\n";
echo "----------------------------------------------------\n";
exit($failed > 0 ? 1 : 0);
