<?php
declare(strict_types=1);

/**
 * Rotina de limpeza física de alertas aceitos expirados (> 24h da criação).
 * Deve ser executada via CLI/cron (não em toda requisição HTTP).
 *
 * Uso: php database/cleanup_expired.php
 */

require_once __DIR__ . '/../src/Config/Database.php';
require_once __DIR__ . '/../src/Services/AuditService.php';

use AmbienteSeguro\Config\Database;
use AmbienteSeguro\Services\AuditService;

try {
    Database::loadEnv();
    $pdo = Database::getConnection();

    $stmt = $pdo->prepare("DELETE FROM bulletins WHERE status = 'ACCEPTED' AND expires_at IS NOT NULL AND expires_at < NOW()");
    $stmt->execute();
    $deletedCount = $stmt->rowCount();

    AuditService::log(
        actorType: 'system',
        actorId: 'cleanup_expired',
        action: 'expired_alerts_purged',
        entityType: 'bulletin',
        entityId: 'batch',
        before: null,
        after: ['deleted_count' => $deletedCount],
        pdo: $pdo
    );

    echo "[OK] Alertas expirados removidos fisicamente: {$deletedCount}\n";
} catch (Throwable $e) {
    fwrite(STDERR, "[ERRO] Falha na limpeza de alertas expirados: " . $e->getMessage() . "\n");
    exit(1);
}
