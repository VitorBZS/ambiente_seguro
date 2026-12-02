<?php
declare(strict_types=1);

namespace AmbienteSeguro\Services;

use AmbienteSeguro\Config\Database;
use PDO;

class AuditService {
    public static function log(
        string $actorType,
        ?string $actorId,
        string $action,
        string $entityType,
        string $entityId,
        ?array $before = null,
        ?array $after = null,
        ?PDO $pdo = null
    ): void {
        $db = $pdo ?? Database::getConnection();
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

        $stmt = $db->prepare("
            INSERT INTO audit_logs (actor_type, actor_id, action, entity_type, entity_id, before_json, after_json, ip_address)
            VALUES (:actor_type, :actor_id, :action, :entity_type, :entity_id, :before_json, :after_json, :ip_address)
        ");

        $stmt->execute([
            ':actor_type' => $actorType,
            ':actor_id' => $actorId,
            ':action' => $action,
            ':entity_type' => $entityType,
            ':entity_id' => $entityId,
            ':before_json' => $before !== null ? json_encode($before, JSON_UNESCAPED_UNICODE) : null,
            ':after_json' => $after !== null ? json_encode($after, JSON_UNESCAPED_UNICODE) : null,
            ':ip_address' => $ip,
        ]);
    }
}

