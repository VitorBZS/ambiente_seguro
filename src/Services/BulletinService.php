<?php
declare(strict_types=1);

namespace AmbienteSeguro\Services;

require_once __DIR__ . '/../Config/Database.php';
require_once __DIR__ . '/AuditService.php';
require_once __DIR__ . '/RAGService.php';
require_once __DIR__ . '/../AI/AIProviderInterface.php';
require_once __DIR__ . '/../AI/GeminiAIProvider.php';

use AmbienteSeguro\Config\Database;
use AmbienteSeguro\AI\AIProviderInterface;
use AmbienteSeguro\AI\GeminiAIProvider;
use PDO;
use Exception;

class BulletinService {
    private PDO $pdo;
    private AIProviderInterface $aiProvider;
    private RAGService $ragService;

    public function __construct(?PDO $pdo = null, ?AIProviderInterface $aiProvider = null, ?RAGService $ragService = null) {
        $this->pdo        = $pdo ?? Database::getConnection();
        $this->aiProvider = $aiProvider ?? new GeminiAIProvider();
        $this->ragService = $ragService ?? new RAGService($this->pdo);
    }

    /**
     * Verifica e incrementa atomicamente as quotas por usuário e global de IA.
     */
    private function checkAndIncrementAiQuota(int $userId): bool {
        $userHourlyMax   = max(1, (int)(getenv('AI_QUOTA_HOURLY_USER') ?: 5));
        $userDailyMax    = max(1, (int)(getenv('AI_QUOTA_DAILY_USER') ?: 20));
        $globalHourlyMax = max(1, (int)(getenv('AI_QUOTA_HOURLY_GLOBAL') ?: 100));
        $globalDailyMax  = max(1, (int)(getenv('AI_QUOTA_DAILY_GLOBAL') ?: 1000));

        $hourKey = gmdate('Y-m-d-H');
        $dayKey  = gmdate('Y-m-d');
        $isSqlite = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';

        $this->pdo->beginTransaction();

        try {
            // 1. Quota global (se tabela existir)
            if ($this->tableExists('ai_global_quota')) {
                $gHourKey = 'hour:' . $hourKey;
                $gDayKey  = 'day:' . $dayKey;
                $lockSql  = $isSqlite
                    ? "SELECT quota_key, hits FROM ai_global_quota WHERE quota_key IN (:hk, :dk)"
                    : "SELECT quota_key, hits FROM ai_global_quota WHERE quota_key IN (:hk, :dk) FOR UPDATE";
                $gStmt = $this->pdo->prepare($lockSql);
                $gStmt->execute([':hk' => $gHourKey, ':dk' => $gDayKey]);
                $gRows = [];
                foreach ($gStmt->fetchAll(PDO::FETCH_ASSOC) as $gr) {
                    $gRows[$gr['quota_key']] = (int)$gr['hits'];
                }

                if (($gRows[$gHourKey] ?? 0) >= $globalHourlyMax || ($gRows[$gDayKey] ?? 0) >= $globalDailyMax) {
                    $this->pdo->rollBack();
                    return false;
                }

                foreach ([$gHourKey, $gDayKey] as $qk) {
                    if (isset($gRows[$qk])) {
                        $updG = $this->pdo->prepare("UPDATE ai_global_quota SET hits = hits + 1 WHERE quota_key = :qk");
                        $updG->execute([':qk' => $qk]);
                    } else {
                        $insG = $this->pdo->prepare("INSERT INTO ai_global_quota (quota_key, hits) VALUES (:qk, 1)");
                        $insG->execute([':qk' => $qk]);
                    }
                }
            }

            // 2. Quota por usuário
            $selSql = $isSqlite
                ? "SELECT hourly_count, daily_count FROM ai_usage_quota WHERE user_id = :uid AND hour_key = :hk"
                : "SELECT hourly_count, daily_count FROM ai_usage_quota WHERE user_id = :uid AND hour_key = :hk FOR UPDATE";
            $sel = $this->pdo->prepare($selSql);
            $sel->execute([':uid' => $userId, ':hk' => $hourKey]);
            $row = $sel->fetch(PDO::FETCH_ASSOC);

            $daySql = $isSqlite
                ? "SELECT COALESCE(SUM(daily_count), 0) AS total FROM ai_usage_quota WHERE user_id = :uid AND day_key = :dk"
                : "SELECT COALESCE(SUM(daily_count), 0) AS total FROM ai_usage_quota WHERE user_id = :uid AND day_key = :dk FOR UPDATE";
            $dayChk = $this->pdo->prepare($daySql);
            $dayChk->execute([':uid' => $userId, ':dk' => $dayKey]);
            $dayTotal = (int)($dayChk->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);

            if ($dayTotal >= $userDailyMax) {
                $this->pdo->rollBack();
                return false;
            }

            if ($row) {
                if ((int)$row['hourly_count'] >= $userHourlyMax) {
                    $this->pdo->rollBack();
                    return false;
                }
                $upd = $this->pdo->prepare("
                    UPDATE ai_usage_quota
                    SET hourly_count = hourly_count + 1,
                        daily_count  = daily_count + 1
                    WHERE user_id = :uid AND hour_key = :hk AND hourly_count < :hmax
                ");
                $upd->execute([':uid' => $userId, ':hk' => $hourKey, ':hmax' => $userHourlyMax]);
                if ($upd->rowCount() !== 1) {
                    $this->pdo->rollBack();
                    return false;
                }
            } else {
                $ins = $this->pdo->prepare("
                    INSERT INTO ai_usage_quota (user_id, hour_key, day_key, hourly_count, daily_count)
                    VALUES (:uid, :hk, :dk, 1, 1)
                ");
                $ins->execute([':uid' => $userId, ':hk' => $hourKey, ':dk' => $dayKey]);
            }

            $this->pdo->commit();
            return true;
        } catch (Exception $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            error_log('[BulletinService::checkAndIncrementAiQuota] Erro: ' . $e->getMessage());
            return false;
        }
    }

    private function tableExists(string $table): bool {
        try {
            if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $stmt = $this->pdo->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name = :t");
                $stmt->execute([':t' => $table]);
                return (bool)$stmt->fetchColumn();
            }
            $stmt = $this->pdo->prepare("
                SELECT COUNT(*)
                FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = DATABASE()
                  AND TABLE_NAME = :t
            ");
            $stmt->execute([':t' => $table]);
            return (int)$stmt->fetchColumn() > 0;
        } catch (Exception $e) {
            return false;
        }
    }

    /**
     * Constrói query de busca RAG baseada nas dimensões e dados reais da execução.
     */
    private function buildRagQuery(array $assessment): string {
        $details = json_decode((string)($assessment['details_json'] ?? '{}'), true) ?: [];
        $dims    = $details['dimensions'] ?? [];
        $terms   = ['alerta', 'boletim', 'defesa_civil', 'preparacao'];

        $dimKeywords = [
            'rain'        => ['chuva', 'precipitacao', 'pluviometro'],
            'river'       => ['rio', 'nivel', 'hidrologia', 'inundacao'],
            'soil'        => ['solo', 'umidade', 'deslizamento', 'encosta'],
            'air_quality' => ['qualidade', 'ar', 'iqar', 'poluentes'],
            'smoke'       => ['fumaca', 'ringelmann', 'queimada'],
            'wind'        => ['vento', 'rajada', 'anemometro'],
        ];

        foreach ($dimKeywords as $dimKey => $words) {
            $state = $dims[$dimKey]['state'] ?? 'INDETERMINATE';
            if ($state !== 'NORMAL' && $state !== 'INDETERMINATE') {
                $terms = array_merge($terms, $words);
            }
        }

        return implode(' ', array_unique($terms));
    }

    private function formatCitations(array $ragChunks): array {
        return array_map(fn($c) => [
            'chunk_code'   => $c['chunk_code'] ?? ('ID-' . ($c['id'] ?? '')),
            'source_id'    => $c['source_id'] ?? null,
            'title'        => $c['title'] ?? '',
            'issuer'       => $c['issuer'] ?? '',
            'section'      => $c['section'] ?? '',
            'printed_page' => $c['printed_page'] ?? null,
            'source_url'   => $c['source_url'] ?? '',
            'jurisdiction' => $c['jurisdiction'] ?? '',
            'citation'     => $c['citation'] ?? '',
            'score'        => isset($c['score']) ? (float)$c['score'] : null,
        ], $ragChunks);
    }

    /**
     * 1. Gera rascunho de boletim (GENERATED) a partir de uma avaliação de risco válida.
     *    Define expires_at = criação + 24h.
     */
    public function generate(int $assessmentId, int $userId): array {
        $stmt = $this->pdo->prepare("SELECT * FROM risk_assessments WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $assessmentId]);
        $assessment = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$assessment) {
            return [404, ['error' => 'assessment_not_found', 'message' => 'Avaliação de risco não encontrada']];
        }

        if ((int)($assessment['owner_id'] ?? 0) !== $userId) {
            return [403, ['error' => 'forbidden', 'message' => 'Esta avaliação não pertence ao usuário autenticado']];
        }

        if (strtolower((string)$assessment['risk_level']) === 'unknown') {
            return [
                422,
                [
                    'error'   => 'unknown_risk_bulletin_blocked',
                    'message' => 'Boletim não pode ser gerado: nível de risco desconhecido.'
                ]
            ];
        }

        if (!$this->checkAndIncrementAiQuota($userId)) {
            return [429, [
                'error'   => 'ai_quota_exceeded',
                'message' => 'Quota de geração de IA excedida. Tente novamente mais tarde.'
            ]];
        }

        $queryTerms = $this->buildRagQuery($assessment);
        $ragChunks  = $this->ragService->search($queryTerms, 5);
        $citations  = $this->formatCitations($ragChunks);

        $aiDraft = $this->aiProvider->generateBulletin($assessment, $ragChunks);
        if ((isset($aiDraft['success']) && !$aiDraft['success']) || empty($aiDraft['title']) || empty($aiDraft['content'])) {
            return [502, [
                'error'   => 'ai_generation_failed',
                'message' => 'Não foi possível gerar o rascunho simulado neste momento.'
            ]];
        }

        $title         = (string)$aiDraft['title'];
        $content       = (string)$aiDraft['content'];
        $runId         = $assessment['run_id'] ?? null;
        // Origem da geração: 'ai' somente quando uma chamada real ao provedor
        // foi concluída com sucesso; caso contrário, 'fallback' (resumo automático).
        $generationSource = ((string)($aiDraft['source'] ?? 'fallback')) === 'ai' ? 'ai' : 'fallback';
        $citationsJson = json_encode($citations, JSON_UNESCAPED_UNICODE);
        $isSqlite      = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $expiresSql    = $isSqlite ? "datetime('now', '+24 hours')" : "NOW() + INTERVAL 24 HOUR";

        $this->pdo->beginTransaction();
        try {
            $insert = $this->pdo->prepare("
                INSERT INTO bulletins (assessment_id, owner_id, run_id, title, content, citations_json, generation_source, status, version, created_by, expires_at)
                VALUES (:aid, :oid, :rid, :title, :content, :cit, :gsrc, 'GENERATED', 1, :uid, {$expiresSql})
            ");
            $insert->execute([
                ':aid'     => $assessmentId,
                ':oid'     => $userId,
                ':rid'     => $runId,
                ':title'   => $title,
                ':content' => $content,
                ':cit'     => $citationsJson,
                ':gsrc'    => $generationSource,
                ':uid'     => $userId,
            ]);
            $bulletinId = (int)$this->pdo->lastInsertId();

            AuditService::log(
                actorType: 'user',
                actorId: (string)$userId,
                action: 'bulletin_generated',
                entityType: 'bulletin',
                entityId: (string)$bulletinId,
                before: null,
                after: [
                    'status'            => 'GENERATED',
                    'version'           => 1,
                    'run_id'            => $runId,
                    'generation_source' => $generationSource,
                    'citations_count'   => count($citations),
                ],
                pdo: $this->pdo
            );

            $this->pdo->commit();

            return [
                201,
                [
                    'status'   => 'created',
                    'bulletin' => [
                        'id'                => $bulletinId,
                        'assessment_id'     => $assessmentId,
                        'run_id'            => $runId,
                        'title'             => $title,
                        'content'           => $content,
                        'citations'         => $citations,
                        'status'            => 'GENERATED',
                        'version'           => 1,
                        'source'            => $generationSource,
                        'generated_by_ai'   => $generationSource === 'ai',
                        'has_rag_support'   => count($citations) > 0,
                    ]
                ]
            ];
        } catch (Exception $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            error_log('[BulletinService::generate] DB error: ' . $e->getMessage());
            return [500, ['error' => 'database_error', 'message' => 'Erro interno ao salvar rascunho de boletim.']];
        }
    }

    /**
     * 2. Aceita o boletim: GENERATED -> ACCEPTED.
     *    Preserva expires_at contado da criação (24h). Rejeita se já expirado.
     */
    public function accept(int $bulletinId, int $userId, int $expectedVersion): array {
        $this->pdo->beginTransaction();
        try {
            $isSqlite = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
            $lockSql = $isSqlite
                ? "SELECT * FROM bulletins WHERE id = :id"
                : "SELECT * FROM bulletins WHERE id = :id FOR UPDATE";
            $checkStmt = $this->pdo->prepare($lockSql);
            $checkStmt->execute([':id' => $bulletinId]);
            $current = $checkStmt->fetch(PDO::FETCH_ASSOC);

            if (!$current) {
                $this->pdo->rollBack();
                return [404, ['error' => 'bulletin_not_found', 'message' => 'Boletim não encontrado']];
            }

            if ((int)$current['owner_id'] !== $userId) {
                $this->pdo->rollBack();
                return [403, ['error' => 'forbidden', 'message' => 'Acesso negado: este boletim não pertence ao usuário autenticado']];
            }

            if ($current['status'] !== 'GENERATED') {
                $this->pdo->rollBack();
                return [409, [
                    'error'          => 'invalid_state_transition',
                    'message'        => "Transição inválida: o boletim está em '{$current['status']}', esperado 'GENERATED'.",
                    'current_status' => $current['status']
                ]];
            }

            if ((int)$current['version'] !== $expectedVersion) {
                $this->pdo->rollBack();
                return [409, [
                    'error'           => 'conflict_concurrency',
                    'message'         => "Conflito de concorrência: versão esperada {$expectedVersion}, atual {$current['version']}.",
                    'current_version' => (int)$current['version'],
                    'current_status'  => $current['status']
                ]];
            }

            // Verifica se já expirou (24h desde a criação)
            if (!empty($current['expires_at'])) {
                $expTs = strtotime((string)$current['expires_at']);
                if ($expTs !== false && $expTs <= time()) {
                    $this->pdo->rollBack();
                    return [409, ['error' => 'bulletin_expired', 'message' => 'Este boletim expirou após 24 horas da criação e não pode mais ser aceito.']];
                }
            }

            $fallbackExp = $isSqlite ? "datetime('now', '+24 hours')" : "NOW() + INTERVAL 24 HOUR";
            $update = $this->pdo->prepare("
                UPDATE bulletins
                SET status     = 'ACCEPTED',
                    version    = version + 1,
                    expires_at = COALESCE(expires_at, {$fallbackExp})
                WHERE id = :id AND version = :ev AND owner_id = :uid
            ");
            $update->execute([':id' => $bulletinId, ':ev' => $expectedVersion, ':uid' => $userId]);

            if ($update->rowCount() === 0) {
                $this->pdo->rollBack();
                return [409, ['error' => 'conflict_concurrency', 'message' => 'Conflito de concorrência na escrita.']];
            }

            AuditService::log(
                actorType: 'user',
                actorId: (string)$userId,
                action: 'bulletin_accepted',
                entityType: 'bulletin',
                entityId: (string)$bulletinId,
                before: ['status' => 'GENERATED', 'version' => (int)$current['version']],
                after: ['status' => 'ACCEPTED', 'version' => (int)$current['version'] + 1],
                pdo: $this->pdo
            );

            $this->pdo->commit();

            $finalStmt = $this->pdo->prepare("SELECT * FROM bulletins WHERE id = :id");
            $finalStmt->execute([':id' => $bulletinId]);
            $updatedBulletin = $finalStmt->fetch(PDO::FETCH_ASSOC);

            return [200, [
                'status'   => 'accepted',
                'message'  => 'Boletim aceito. Visível em Alertas até 24 horas após a criação.',
                'bulletin' => $updatedBulletin
            ]];
        } catch (Exception $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            error_log('[BulletinService::accept] DB error: ' . $e->getMessage());
            return [500, ['error' => 'database_error', 'message' => 'Erro interno ao aceitar boletim.']];
        }
    }

    /**
     * 3. Recusa o boletim: apaga FISICAMENTE bulletin + assessment + telemetria da execução (run_id)
     *    e remove registros identificáveis do boletim recusado.
     */
    public function decline(int $bulletinId, int $userId): array {
        $this->pdo->beginTransaction();
        try {
            $isSqlite = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
            $lockSql = $isSqlite
                ? "SELECT * FROM bulletins WHERE id = :id"
                : "SELECT * FROM bulletins WHERE id = :id FOR UPDATE";
            $bStmt = $this->pdo->prepare($lockSql);
            $bStmt->execute([':id' => $bulletinId]);
            $bulletin = $bStmt->fetch(PDO::FETCH_ASSOC);

            if (!$bulletin) {
                $this->pdo->rollBack();
                return [404, ['error' => 'bulletin_not_found', 'message' => 'Boletim não encontrado']];
            }

            if ((int)$bulletin['owner_id'] !== $userId) {
                $this->pdo->rollBack();
                return [403, ['error' => 'forbidden', 'message' => 'Acesso negado: este boletim não pertence ao usuário autenticado']];
            }

            if ($bulletin['status'] !== 'GENERATED') {
                $this->pdo->rollBack();
                return [409, ['error' => 'invalid_state_transition', 'message' => 'Somente boletins em rascunho (GENERATED) podem ser recusados.']];
            }

            $assessmentId = (int)($bulletin['assessment_id'] ?? 0);
            $runId = $bulletin['run_id'] ?? null;

            if ($assessmentId > 0) {
                $aStmt = $this->pdo->prepare("SELECT id, owner_id, run_id FROM risk_assessments WHERE id = :id");
                $aStmt->execute([':id' => $assessmentId]);
                $assessment = $aStmt->fetch(PDO::FETCH_ASSOC);
                if ($assessment && empty($runId) && !empty($assessment['run_id'])) {
                    $runId = $assessment['run_id'];
                }
            }

            // 1. Apagar o boletim
            $delBulletin = $this->pdo->prepare("DELETE FROM bulletins WHERE id = :id AND owner_id = :uid");
            $delBulletin->execute([':id' => $bulletinId, ':uid' => $userId]);

            // 2. Apagar o assessment (se owner_id bater)
            if ($assessmentId > 0) {
                $delAssessment = $this->pdo->prepare("DELETE FROM risk_assessments WHERE id = :id AND owner_id = :uid");
                $delAssessment->execute([':id' => $assessmentId, ':uid' => $userId]);
            }

            // 3. Apagar telemetria exatamente pela execução (run_id) e owner_id
            if (!empty($runId)) {
                $delTelemetry = $this->pdo->prepare("DELETE FROM telemetry WHERE owner_id = :uid AND run_id = :rid");
                $delTelemetry->execute([':uid' => $userId, ':rid' => $runId]);
            }

            // 4. Remover trilhas identificáveis do boletim recusado
            $delAudit = $this->pdo->prepare("DELETE FROM audit_logs WHERE entity_type = 'bulletin' AND entity_id = :bid");
            $delAudit->execute([':bid' => (string)$bulletinId]);

            $this->pdo->commit();

            return [200, ['status' => 'declined_and_deleted', 'message' => 'Boletim recusado. Dados da execução descartados.']];
        } catch (Exception $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            error_log('[BulletinService::decline] DB error: ' . $e->getMessage());
            return [500, ['error' => 'database_error', 'message' => 'Erro interno ao recusar boletim.']];
        }
    }

    /**
     * 4. Exclui fisicamente um alerta aceito pertencente ao usuário autenticado.
     */
    public function deleteAlert(int $alertId, int $userId): array {
        $stmt = $this->pdo->prepare("SELECT id, owner_id, status FROM bulletins WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $alertId]);
        $bulletin = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$bulletin) {
            return [404, ['error' => 'alert_not_found', 'message' => 'Alerta não encontrado.']];
        }

        if ((int)$bulletin['owner_id'] !== $userId) {
            return [403, ['error' => 'forbidden', 'message' => 'Acesso negado: este alerta não pertence ao usuário autenticado.']];
        }

        $del = $this->pdo->prepare("DELETE FROM bulletins WHERE id = :id AND owner_id = :uid");
        $del->execute([':id' => $alertId, ':uid' => $userId]);

        AuditService::log(
            actorType: 'user',
            actorId: (string)$userId,
            action: 'alert_deleted',
            entityType: 'bulletin',
            entityId: (string)$alertId,
            before: ['status' => $bulletin['status']],
            after: ['deleted' => true],
            pdo: $this->pdo
        );

        return [200, ['status' => 'deleted', 'message' => 'Alerta excluído com sucesso.']];
    }
}
