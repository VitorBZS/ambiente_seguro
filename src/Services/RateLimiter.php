<?php
declare(strict_types=1);

namespace AmbienteSeguro\Services;

use AmbienteSeguro\Config\Database;
use PDO;

/**
 * RateLimiter persistente em banco de dados (não depende de sessão/cookies).
 */
class RateLimiter {
    private PDO $pdo;

    public function __construct(?PDO $pdo = null) {
        $this->pdo = $pdo ?? Database::getConnection();
    }

    /**
     * Registra uma tentativa e retorna true se permitida, false se excedeu o limite.
     */
    public function allow(string $bucket, string $identifier, int $maxHits, int $windowSeconds): bool {
        $keyHash = hash('sha256', $bucket . ':' . $identifier);
        $nowTs   = time();
        $nowStr  = gmdate('Y-m-d H:i:s', $nowTs);
        $isSqlite = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';

        $startedTx = false;
        if (!$this->pdo->inTransaction()) {
            $this->pdo->beginTransaction();
            $startedTx = true;
        }

        try {
            $lockSql = $isSqlite
                ? "SELECT hits, window_start FROM rate_limits WHERE key_hash = :kh LIMIT 1"
                : "SELECT hits, window_start FROM rate_limits WHERE key_hash = :kh LIMIT 1 FOR UPDATE";
            $sel = $this->pdo->prepare($lockSql);
            $sel->execute([':kh' => $keyHash]);
            $row = $sel->fetch(PDO::FETCH_ASSOC);

            if (!$row) {
                $ins = $this->pdo->prepare("
                    INSERT INTO rate_limits (key_hash, hits, window_start)
                    VALUES (:kh, 1, :ws)
                ");
                $ins->execute([':kh' => $keyHash, ':ws' => $nowStr]);
                if ($startedTx) {
                    $this->pdo->commit();
                }
                return true;
            }

            $windowStartTs = strtotime((string)$row['window_start'] . ' UTC') ?: 0;
            $hits = (int)$row['hits'];

            if (($nowTs - $windowStartTs) >= $windowSeconds) {
                $upd = $this->pdo->prepare("
                    UPDATE rate_limits SET hits = 1, window_start = :ws WHERE key_hash = :kh
                ");
                $upd->execute([':ws' => $nowStr, ':kh' => $keyHash]);
                if ($startedTx) {
                    $this->pdo->commit();
                }
                return true;
            }

            if ($hits >= $maxHits) {
                if ($startedTx) {
                    $this->pdo->commit();
                }
                return false;
            }

            $upd = $this->pdo->prepare("
                UPDATE rate_limits SET hits = hits + 1 WHERE key_hash = :kh
            ");
            $upd->execute([':kh' => $keyHash]);

            if ($startedTx) {
                $this->pdo->commit();
            }
            return true;
        } catch (\Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            error_log("[RateLimiter] Erro: " . $e->getMessage());
            // Fail-closed em caso de erro de banco em endpoint protegido
            return false;
        }
    }
}
