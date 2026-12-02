<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../src/Services/AuditService.php';
require_once __DIR__ . '/../src/Services/RAGService.php';
require_once __DIR__ . '/../src/AI/AIProviderInterface.php';
require_once __DIR__ . '/../src/AI/GeminiAIProvider.php';
require_once __DIR__ . '/../src/Services/BulletinService.php';

use AmbienteSeguro\Services\RAGService;
use AmbienteSeguro\Services\BulletinService;

$pdo = initIsolatedTestDb();

echo "====================================================\n";
echo "   EXECUÇÃO DE TESTES - BOLETINS, IA/RAG & PUBLISHER (FASE 5)\n";
echo "   Banco Isolado: " . getenv('DB_NAME') . "\n";
echo "====================================================\n\n";

$passCount = 0;
$failCount = 0;

function assertTest(string $desc, bool $condition, string $detail = ''): void {
    global $passCount, $failCount;
    if ($condition) {
        echo " [PASS] {$desc}\n";
        $passCount++;
    } else {
        echo " [FAIL] {$desc} " . ($detail ? "({$detail})" : "") . "\n";
        $failCount++;
    }
}

$responsibleId = (int)$pdo->query("SELECT id FROM users WHERE username = 'test_responsible' LIMIT 1")->fetchColumn();

$stmtValid = $pdo->prepare("
    INSERT INTO risk_assessments (station_id, score_final, risk_level, details_json)
    VALUES ('STATION-RIVER-01', 75, 'critical', '{\"test\": true}')
");
$stmtValid->execute();
$validAssessmentId = (int)$pdo->lastInsertId();

$stmtUnknown = $pdo->prepare("
    INSERT INTO risk_assessments (station_id, score_final, risk_level, details_json)
    VALUES ('STATION-RIVER-01', NULL, 'unknown', '{\"missing_or_unreliable\": [\"soil_moisture\"]}')
");
$stmtUnknown->execute();
$unknownAssessmentId = (int)$pdo->lastInsertId();

$ragService = new RAGService($pdo);
$bulletinService = new BulletinService($pdo);

// TESTE 1: RAG FULLTEXT Search
$chunks = $ragService->search('inundação rio');
assertTest('1a. RAG FULLTEXT retorna chunks relevantes', count($chunks) > 0 && !empty($chunks[0]['content']));

$emptyChunks = $ragService->search('palavra_completamente_inexistente_xyz_123');
assertTest('1b. RAG FULLTEXT retorna vazio para busca sem ocorrências', count($emptyChunks) === 0);

// TESTE 2: Bloqueio estrito de boletim para risk_level = unknown
[$statusBlock, $respBlock] = $bulletinService->generate($unknownAssessmentId, $responsibleId);
assertTest('2. Geração de boletim para avaliação UNKNOWN é estritamente bloqueada com 422',
    $statusBlock === 422 && ($respBlock['error'] ?? '') === 'unknown_risk_bulletin_blocked');

// TESTE 3: Geração bem-sucedida para avaliação válida (GENERATED, version = 1)
[$statusGen, $respGen] = $bulletinService->generate($validAssessmentId, $responsibleId);
$bulletinId = $respGen['bulletin']['id'] ?? 0;
assertTest('3. Geração bem-sucedida com estado GENERATED e version=1',
    $statusGen === 201 && ($respGen['bulletin']['status'] ?? '') === 'GENERATED' && ($respGen['bulletin']['version'] ?? 0) === 1);

// TESTE 4: Transição de estado inválida direta (GENERATED -> PUBLISHED deve falhar com 409)
[$statusJump] = $bulletinService->publish($bulletinId, 'FAKE-APP', $responsibleId, 1);
assertTest('4. Transição inválida direta GENERATED -> PUBLISHED bloqueada com 409', $statusJump === 409);

// TESTE 5: Submissão para aprovação (GENERATED -> PENDING_APPROVAL)
[$statusSub, $respSub] = $bulletinService->submitForApproval($bulletinId, $responsibleId, 1);
assertTest('5. Submissão transita para PENDING_APPROVAL com version incrementada para 2',
    $statusSub === 200 && $respSub['bulletin']['status'] === 'PENDING_APPROVAL' && (int)$respSub['bulletin']['version'] === 2);

// TESTE 6: Conflito de concorrência (409 Conflict)
[$statusConflict, $respConflict] = $bulletinService->approve($bulletinId, $responsibleId, 1);
assertTest('6. Conflito de concorrência detectado com 409 ao enviar versão defasada',
    $statusConflict === 409 && ($respConflict['error'] ?? '') === 'conflict_concurrency');

// TESTE 7: Aprovação correta (PENDING_APPROVAL -> APPROVED, version = 3, gera approval_id)
[$statusAppr, $respAppr] = $bulletinService->approve($bulletinId, $responsibleId, 2);
$approvalId = $respAppr['bulletin']['approval_id'] ?? '';
assertTest('7. Aprovação transita para APPROVED com version 3 e gera approval_id válido',
    $statusAppr === 200 && $respAppr['bulletin']['status'] === 'APPROVED' && (int)$respAppr['bulletin']['version'] === 3 && str_starts_with($approvalId, 'APPR-'));

// TESTE 8: Tentativa de publicação com approval_id incorreto -> 422
[$statusBadAppr] = $bulletinService->publish($bulletinId, 'APPR-INCORRETO', $responsibleId, 3);
assertTest('8. Publicação rejeita approval_id incorreto com 422', $statusBadAppr === 422);

// TESTE 9: Publicação correta (APPROVED -> PUBLISHED, version = 4)
[$statusPub, $respPub] = $bulletinService->publish($bulletinId, $approvalId, $responsibleId, 3);
assertTest('9a. Publicação transita para PUBLISHED com version 4',
    $statusPub === 200 && $respPub['bulletin']['status'] === 'PUBLISHED' && (int)$respPub['bulletin']['version'] === 4);
assertTest('9b. Publicação inclui aviso de despacho simulado DEMO',
    str_contains($respPub['dispatch_simulation'] ?? '', '[DEMO] Despacho simulado registrado. SIMULAÇÃO SMS NÃO ENVIADO.'));

// TESTE 10: Fluxo de Rejeição (GENERATED -> PENDING_APPROVAL -> REJECTED)
[$sGen2, $rGen2] = $bulletinService->generate($validAssessmentId, $responsibleId);
$bId2 = $rGen2['bulletin']['id'];
$bulletinService->submitForApproval($bId2, $responsibleId, 1);
[$statusRej, $respRej] = $bulletinService->reject($bId2, $responsibleId, 2, 'Dados pluviométricos divergentes');
assertTest('10a. Boletim rejeitado transita para REJECTED com version 3',
    $statusRej === 200 && $respRej['bulletin']['status'] === 'REJECTED' && (int)$respRej['bulletin']['version'] === 3);

[$sRejAppr] = $bulletinService->approve($bId2, $responsibleId, 3);
assertTest('10b. Tentativa de aprovar boletim já rejeitado bloqueada com 409', $sRejAppr === 409);

echo "\n----------------------------------------------------\n";
echo "RESULTADO: {$passCount} passaram, {$failCount} falharam.\n";
echo "----------------------------------------------------\n";

if ($failCount > 0) {
    exit(1);
}
