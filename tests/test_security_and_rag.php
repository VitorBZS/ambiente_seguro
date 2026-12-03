<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Services/AuditService.php';
require_once __DIR__ . '/../src/Services/IQArService.php';
require_once __DIR__ . '/../src/Services/RiskEngine.php';
require_once __DIR__ . '/../src/Services/TelemetryService.php';
require_once __DIR__ . '/../src/Services/RAGService.php';
require_once __DIR__ . '/../src/AI/AIProviderInterface.php';
require_once __DIR__ . '/../src/AI/GeminiAIProvider.php';
require_once __DIR__ . '/../src/Services/BulletinService.php';
require_once __DIR__ . '/../src/Services/MailerInterface.php';
require_once __DIR__ . '/../src/Services/RateLimiter.php';
require_once __DIR__ . '/../src/Auth/AuthService.php';

use AmbienteSeguro\Auth\AuthService;
use AmbienteSeguro\AI\AIProviderInterface;
use AmbienteSeguro\AI\GeminiAIProvider;
use AmbienteSeguro\Services\BulletinService;
use AmbienteSeguro\Services\MailerInterface;
use AmbienteSeguro\Services\RAGService;
use AmbienteSeguro\Services\RateLimiter;
use AmbienteSeguro\Services\RiskEngine;
use AmbienteSeguro\Services\TelemetryService;

$passed = 0;
$failed = 0;

function assertEq($actual, $expected, string $label): void {
    global $passed, $failed;
    if ($actual === $expected) {
        $passed++;
    } else {
        $failed++;
        echo "[FAIL] {$label}: expected " . var_export($expected, true) . ", got " . var_export($actual, true) . "\n";
    }
}

function assertTrue(bool $cond, string $label): void {
    assertEq($cond, true, $label);
}

function createIsolatedSqliteDb(): PDO {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->sqliteCreateFunction('NOW', fn() => gmdate('Y-m-d H:i:s'), 0);
    $pdo->sqliteCreateFunction('UNIX_TIMESTAMP', fn(?string $dt = null) => $dt ? (int)strtotime($dt) : time());

    $pdo->exec("
        CREATE TABLE users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            username TEXT NOT NULL UNIQUE,
            email TEXT NOT NULL DEFAULT '',
            email_verified INTEGER NOT NULL DEFAULT 0,
            email_verification_token TEXT NULL,
            email_verification_expires TEXT NULL,
            password_reset_token TEXT NULL,
            password_reset_expires TEXT NULL,
            password_hash TEXT NOT NULL,
            role TEXT NOT NULL,
            is_active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE stations (
            id TEXT PRIMARY KEY,
            sector_id TEXT NOT NULL,
            device_uid TEXT NOT NULL,
            name TEXT NOT NULL,
            latitude REAL NOT NULL,
            longitude REAL NOT NULL,
            bankfull_level_cm INTEGER DEFAULT 300,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE sensors (
            id TEXT PRIMARY KEY,
            station_id TEXT NOT NULL,
            measurement TEXT NOT NULL,
            unit TEXT NOT NULL,
            is_active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE telemetry (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            measurement_id TEXT NULL,
            station_id TEXT NOT NULL,
            owner_id INTEGER NULL,
            run_id TEXT NULL,
            sensor_id TEXT NOT NULL,
            sensor_type TEXT NULL,
            measurement TEXT NOT NULL,
            value REAL NOT NULL,
            unit TEXT NOT NULL,
            quality_effective REAL NOT NULL DEFAULT 1.0,
            quality_state TEXT NOT NULL DEFAULT 'VALID',
            sequence INTEGER NULL,
            is_late INTEGER NOT NULL DEFAULT 0,
            timestamp TEXT NOT NULL,
            received_at TEXT NULL DEFAULT CURRENT_TIMESTAMP,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE(measurement_id, measurement)
        );
        CREATE TABLE risk_assessments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            station_id TEXT NOT NULL,
            owner_id INTEGER NULL,
            run_id TEXT NULL,
            score_final INTEGER NULL,
            risk_level TEXT NOT NULL,
            details_json TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE bulletins (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            assessment_id INTEGER NULL,
            owner_id INTEGER NULL,
            run_id TEXT NULL,
            title TEXT NOT NULL,
            content TEXT NOT NULL,
            citations_json TEXT NULL,
            generation_source TEXT NULL,
            status TEXT NOT NULL DEFAULT 'GENERATED',
            approval_id TEXT NULL,
            version INTEGER NOT NULL DEFAULT 1,
            created_by INTEGER NULL,
            reviewed_by INTEGER NULL,
            published_by INTEGER NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            expires_at TEXT NULL
        );
        CREATE TABLE ai_usage_quota (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            hour_key TEXT NOT NULL,
            day_key TEXT NOT NULL,
            hourly_count INTEGER NOT NULL DEFAULT 0,
            daily_count INTEGER NOT NULL DEFAULT 0,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE(user_id, hour_key)
        );
        CREATE TABLE ai_global_quota (
            quota_key TEXT PRIMARY KEY,
            hits INTEGER NOT NULL DEFAULT 0,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE rate_limits (
            key_hash TEXT PRIMARY KEY,
            hits INTEGER NOT NULL DEFAULT 1,
            window_start TEXT NOT NULL,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE audit_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            actor_type TEXT NOT NULL,
            actor_id TEXT NULL,
            action TEXT NOT NULL,
            entity_type TEXT NOT NULL,
            entity_id TEXT NOT NULL,
            before_json TEXT NULL,
            after_json TEXT NULL,
            ip_address TEXT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE document_sources (
            id TEXT PRIMARY KEY,
            title TEXT NOT NULL,
            issuer TEXT NOT NULL,
            author TEXT NULL,
            publication_date TEXT NULL,
            version TEXT NULL,
            jurisdiction TEXT NULL,
            source_url TEXT NULL,
            license_or_usage_terms TEXT NULL,
            status TEXT NOT NULL DEFAULT 'pending_document',
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE document_chunks (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            chunk_code TEXT NULL,
            source_id TEXT NULL,
            title TEXT NOT NULL,
            section TEXT NOT NULL,
            printed_page INTEGER NULL,
            content TEXT NOT NULL,
            citation TEXT NULL,
            topics_json TEXT NULL,
            status TEXT NOT NULL DEFAULT 'draft_for_human_review',
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
    ");

    $pdo->exec("INSERT INTO stations (id, sector_id, device_uid, name, latitude, longitude, bankfull_level_cm) VALUES
        ('STATION-01', 'environment', 'ESP32-SIM-01', 'Estação 01', -21.6, -48.36, 300)");
    $pdo->exec("INSERT INTO sensors (id, station_id, measurement, unit, is_active) VALUES
        ('SENSOR-RAIN-01', 'STATION-01', 'rain_rate_mm_h', 'mm/h', 1),
        ('SENSOR-TEMP_HUMIDITY-01', 'STATION-01', 'temperature_c', '°C', 1),
        ('SENSOR-AIR_QUALITY-01', 'STATION-01', 'pm10_ug_m3', 'µg/m³', 1),
        ('SENSOR-SMOKE-01', 'STATION-01', 'ringelmann_grade', 'grade', 1),
        ('SENSOR-RIVER_LEVEL-01', 'STATION-01', 'level_cm', 'cm', 1),
        ('SENSOR-SOIL_MOISTURE-01', 'STATION-01', 'vwc_pct', '%', 1),
        ('SENSOR-WIND-01', 'STATION-01', 'wind_speed_m_s', 'm/s', 1)");

    return $pdo;
}

$pdo = createIsolatedSqliteDb();

// =========================================================================
// 1. Auth: cadastro sem verificação de e-mail (MVP), mailer no reset,
//    tokens com hash, resposta neutra de reset, rate limit
// =========================================================================
$unconfiguredMailer = new class implements MailerInterface {
    public function isConfigured(): bool { return false; }
    public function send(string $toEmail, string $subject, string $bodyText): bool { return false; }
};
$authNoMail = new AuthService($pdo, $unconfiguredMailer, new RateLimiter($pdo));
$csrf = $authNoMail->getOrCreateCsrfToken();

// MVP: o cadastro não depende do mailer (conta criada já ativa, sem confirmação de e-mail).
[$regNoMailCode, $_] = $authNoMail->register('a@example.com', 'StrongPass#123', $csrf);
assertEq($regNoMailCode, 201, 'Register succeeds without mailer (MVP: no e-mail confirmation)');

// A recuperação de senha continua exigindo mailer configurado.
[$rstNoMailCode, $_] = $authNoMail->requestPasswordReset('a@example.com');
assertEq($rstNoMailCode, 503, 'Password reset request returns 503 when mailer is not configured');

$sentEmails = [];
$mockMailer = new class($sentEmails) implements MailerInterface {
    private array $log;
    public function __construct(array &$log) { $this->log = &$log; }
    public function isConfigured(): bool { return true; }
    public function send(string $toEmail, string $subject, string $bodyText): bool {
        $this->log[] = ['to' => $toEmail, 'subject' => $subject, 'body' => $bodyText];
        return true;
    }
};

$auth = new AuthService($pdo, $mockMailer, new RateLimiter($pdo));
[$regCode1, $regResp1] = $auth->register('user1@example.com', 'StrongPass#123', $csrf);
assertEq($regCode1, 201, 'Register succeeds with configured mailer');
assertTrue(!isset($regResp1['verification_token']), 'Register never returns verification_token in API response');
assertEq(count($sentEmails), 0, 'Register sends no e-mail (MVP: no confirmation link)');

// Register second user for isolation tests (no verification step in MVP)
[$regCode2, $_] = $auth->register('user2@example.com', 'StrongPass#123', $csrf);
assertEq($regCode2, 201, 'Second user registered');

// Password reset: neutral response for unknown email & no token in response
[$rstUnkCode, $rstUnkResp] = $auth->requestPasswordReset('nobody@example.com');
assertEq($rstUnkCode, 200, 'Reset request for unknown email returns 200');
assertTrue(!isset($rstUnkResp['reset_token']), 'Reset request never returns reset_token');

[$rstOkCode, $rstOkResp] = $auth->requestPasswordReset('user1@example.com');
assertEq($rstOkCode, 200, 'Reset request for known email returns 200');
assertEq($rstOkResp['message'], $rstUnkResp['message'], 'Reset request response is neutral');
preg_match('/token=([a-f0-9]{64})/', $sentEmails[count($sentEmails) - 1]['body'], $mRst);
$rawResetToken = $mRst[1] ?? '';
assertTrue(strlen($rawResetToken) === 64, 'Reset email contains 64-char token');
// O token guardado no banco precisa ser hash SHA-256, nunca texto puro.
$dbResetToken = $pdo->query("SELECT password_reset_token FROM users WHERE email = 'user1@example.com'")->fetchColumn();
assertEq($dbResetToken, hash('sha256', $rawResetToken), 'DB stores SHA-256 hash of reset token');

// Reset password atomically & single-use
[$rpCode1, $_] = $auth->resetPassword($rawResetToken, 'NewStrong#456', $csrf);
assertEq($rpCode1, 200, 'Password reset succeeds');
[$rpCode2, $_] = $auth->resetPassword($rawResetToken, 'AnotherStrong#789', $csrf);
assertEq($rpCode2, 400, 'Reset token is single-use');

// Rate limiter test (DB-backed)
$rl = new RateLimiter($pdo);
assertTrue($rl->allow('test_bucket', '10.0.0.1', 2, 60), 'RateLimit hit 1 allowed');
assertTrue($rl->allow('test_bucket', '10.0.0.1', 2, 60), 'RateLimit hit 2 allowed');
assertTrue(!$rl->allow('test_bucket', '10.0.0.1', 2, 60), 'RateLimit hit 3 blocked');

// =========================================================================
// 2. Telemetry validation, units, run_id, and user isolation
// =========================================================================
$telemetry = new TelemetryService($pdo);
$nowIso = gmdate('Y-m-d\TH:i:s\Z');

// Reject missing owner
[$noOwnerCode, $_] = $telemetry->ingest([
    'schema_version' => '1.0',
    'measurement_id' => '10000000-0000-4000-8000-000000000001',
    'station_id' => 'STATION-01',
    'sensor_id' => 'SENSOR-RAIN-01',
    'sensor_type' => 'rain',
    'measured_at' => $nowIso,
    'sequence' => 1,
    'simulation' => true,
    'measurements' => ['rain_rate_mm_h' => 10.0],
    'owner_id' => 1, // must be ignored when ownerId arg is 0
], 'worker', 0);
assertEq($noOwnerCode, 401, 'Telemetry rejects missing trusted owner_id even if payload has owner_id');

// Reject unknown measurement
[$unkMeasCode, $_] = $telemetry->ingest([
    'schema_version' => '1.0',
    'measurement_id' => '10000000-0000-4000-8000-000000000002',
    'station_id' => 'STATION-01',
    'sensor_id' => 'SENSOR-RAIN-01',
    'sensor_type' => 'rain',
    'measured_at' => $nowIso,
    'sequence' => 1,
    'simulation' => true,
    'measurements' => ['mystery_metric' => 42.0],
], 'simulator_user:1', 1);
assertEq($unkMeasCode, 422, 'Telemetry rejects unknown measurement');

// Reject incompatible sensor_type
[$incompCode, $_] = $telemetry->ingest([
    'schema_version' => '1.0',
    'measurement_id' => '10000000-0000-4000-8000-000000000003',
    'station_id' => 'STATION-01',
    'sensor_id' => 'SENSOR-RAIN-01',
    'sensor_type' => 'rain',
    'measured_at' => $nowIso,
    'sequence' => 1,
    'simulation' => true,
    'measurements' => ['wind_speed_m_s' => 12.0],
], 'simulator_user:1', 1);
assertEq($incompCode, 422, 'Telemetry rejects measurement incompatible with sensor_type');

// Reject unexpected unit
[$badUnitCode, $_] = $telemetry->ingest([
    'schema_version' => '1.0',
    'measurement_id' => '10000000-0000-4000-8000-000000000004',
    'station_id' => 'STATION-01',
    'sensor_id' => 'SENSOR-RAIN-01',
    'sensor_type' => 'rain',
    'measured_at' => $nowIso,
    'sequence' => 1,
    'simulation' => true,
    'measurements' => ['rain_rate_mm_h' => 12.0],
    'units' => ['rain_rate_mm_h' => 'cm/s'],
], 'simulator_user:1', 1);
assertEq($badUnitCode, 422, 'Telemetry rejects unexpected unit');

// Stale observed timestamp -> RiskEngine returns INDETERMINATE even if received_at is now
$staleIso = gmdate('Y-m-d\TH:i:s\Z', time() - 600); // 10 min ago (> 180s stale)
[$staleCode, $staleResp] = $telemetry->ingest([
    'schema_version' => '1.0',
    'run_id' => 'run-stale-001',
    'measurement_id' => '10000000-0000-4000-8000-000000000005',
    'station_id' => 'STATION-01',
    'sensor_id' => 'SENSOR-RAIN-01',
    'sensor_type' => 'rain',
    'measured_at' => $staleIso,
    'sequence' => 1,
    'simulation' => true,
    'measurements' => ['rain_rate_mm_h' => 10.0],
], 'simulator_user:1', 1);
assertEq($staleCode, 201, 'Stale observation ingested');
assertEq($staleResp['assessment']['overall_state'], 'INDETERMINATE', 'Stale observed timestamp yields INDETERMINATE');

// Batch ingestion with run_id for User 1 (Run A) and User 2 (Run B)
$makeRun = function (string $runId, float $rainRate, float $levelCm, float $vwcPct) use ($nowIso): array {
    $mkUuid = fn() => sprintf(
        '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
        random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0xffff),
        random_int(0, 0x0fff) | 0x4000, random_int(0, 0x3fff) | 0x8000,
        random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0xffff)
    );
    return [
        [
            'schema_version' => '1.0', 'run_id' => $runId, 'measurement_id' => $mkUuid(),
            'station_id' => 'STATION-01', 'sensor_id' => 'SENSOR-RAIN-01', 'sensor_type' => 'rain',
            'measured_at' => $nowIso, 'sequence' => 10, 'simulation' => true,
            'measurements' => ['rain_rate_mm_h' => $rainRate],
        ],
        [
            'schema_version' => '1.0', 'run_id' => $runId, 'measurement_id' => $mkUuid(),
            'station_id' => 'STATION-01', 'sensor_id' => 'SENSOR-RIVER_LEVEL-01', 'sensor_type' => 'river_level',
            'measured_at' => $nowIso, 'sequence' => 10, 'simulation' => true,
            'measurements' => ['level_cm' => $levelCm],
        ],
        [
            'schema_version' => '1.0', 'run_id' => $runId, 'measurement_id' => $mkUuid(),
            'station_id' => 'STATION-01', 'sensor_id' => 'SENSOR-SOIL_MOISTURE-01', 'sensor_type' => 'soil_moisture',
            'measured_at' => $nowIso, 'sequence' => 10, 'simulation' => true,
            'measurements' => ['vwc_pct' => $vwcPct],
        ],
    ];
};

[$b1Code, $b1Resp] = $telemetry->ingestBatch($makeRun('run-user1-keep', 2.0, 100.0, 20.0), 'simulator_user:1', 1, 'run-user1-keep');
assertEq($b1Code, 201, 'User 1 Run 1 batch ingested');
[$b1bCode, $b1bResp] = $telemetry->ingestBatch($makeRun('run-user1-decline', 55.0, 280.0, 50.0), 'simulator_user:1', 1, 'run-user1-decline');
assertEq($b1bCode, 201, 'User 1 Run 2 batch ingested');
[$b2Code, $b2Resp] = $telemetry->ingestBatch($makeRun('run-user2-iso', 0.1, 50.0, 10.0), 'simulator_user:2', 2, 'run-user2-iso');
assertEq($b2Code, 201, 'User 2 batch ingested');

// =========================================================================
// 3. RAG: draft_for_human_review blocked, approved retrieved with citations, low relevance -> []
// =========================================================================
$pdo->exec("INSERT INTO document_sources (id, title, issuer, publication_date, version, jurisdiction, source_url, status) VALUES
    ('D01-DRAFT', 'Guia Federal (Rascunho)', 'MDR/SEDEC', '2021', '2a ed', 'Brasil', 'https://example.gov.br/d01', 'draft_for_human_review'),
    ('D99-APPR',  'Guia Educacional Aprovado', 'Instituição Teste', '2026', '1a ed', 'Educacional', 'https://example.edu.br/d99', 'approved')
");
$pdo->exec("INSERT INTO document_chunks (chunk_code, source_id, title, section, printed_page, content, citation, status) VALUES
    ('D01-CH001', 'D01-DRAFT', 'Guia Federal (Rascunho)', 'Parte I', 5, 'Alerta de inundação e chuva intensa para preparação.', 'MDR 2021 p. 5', 'draft_for_human_review'),
    ('D99-CH001', 'D99-APPR',  'Guia Educacional Aprovado', 'Seção Chuva e Rio', 12, 'Monitoramento simulado de chuva intensa, nível do rio e inundação.', 'Instituição Teste, 2026, p. 12', 'approved')
");

$rag = new RAGService($pdo, 0.15);
$hits = $rag->search('chuva intensa rio inundação', 5);
assertEq(count($hits), 1, 'RAG retrieves only approved chunk, ignoring draft_for_human_review');
assertEq($hits[0]['chunk_code'], 'D99-CH001', 'RAG returns exact approved chunk_code');
assertEq($hits[0]['source_url'], 'https://example.edu.br/d99', 'RAG preserves traceable source_url');

$noHits = $rag->search('terremoto vulcão tsunami', 5);
assertEq(count($noHits), 0, 'RAG returns empty when relevance is below threshold');

// =========================================================================
// 4. AI Provider & Prompt Injection & Fallback
// =========================================================================
$aiFallback = new GeminiAIProvider('dummy_mock_key');
$fb = $aiFallback->generateBulletin(['risk_level' => 'ALERT', 'station_id' => 'STATION-01', 'run_id' => 'run-x', 'details' => ['overall_state' => 'ALERT', 'dimensions' => []]], []);
assertTrue(!str_contains(mb_strtoupper($fb['title'], 'UTF-8'), '[SIMULADO]'), 'Fallback title does not include SIMULADO prefix');
// O conteúdo do boletim traz apenas aviso + recomendações. As fontes documentais
// são exibidas separadamente na interface, não no corpo do boletim.
$fbText = (string)($fb['content'] ?? '');
assertTrue(!str_contains($fbText, 'BOLETIM OPERACIONAL DA DEFESA CIVIL'), 'Fallback does not claim official Defesa Civil operational bulletin');
assertTrue(str_contains($fbText, 'simulação educacional') || str_contains(mb_strtolower($fbText, 'UTF-8'), 'simulação'), 'Fallback keeps educational/simulation notice');
assertTrue(str_contains($fbText, 'Recomendações à população'), 'Fallback includes a heading for recommendations');
assertTrue(str_contains($fbText, 'Não há dados suficientes'), 'Fallback indicates when there is no data for recommendations');

$outputValidator = (new ReflectionClass($aiFallback))->getMethod('validateAiOutput');
$outputValidator->setAccessible(true);
$validatedAiOutput = $outputValidator->invoke($aiFallback, [
    'title' => '[SIMULADO] Boletim de orientação',
    'content' => "Aviso: simulação educacional.\nEvite áreas sujeitas a alagamento.",
]);
assertEq($validatedAiOutput['title'], 'Boletim de orientação', 'AI title removes SIMULADO prefix');
assertTrue(str_contains($validatedAiOutput['content'], 'Recomendações à população'), 'AI output gets recommendation heading');

// =========================================================================
// 5. Bulletin lifecycle: Generate, Citations, Isolation, Accept, Decline (by run_id), Expiry
// =========================================================================
$bulletinSvc = new BulletinService($pdo, $aiFallback, $rag);
$assessIdToDecline = (int)$b1bResp['assessment']['id'];
$assessIdToKeep    = (int)$b1Resp['assessment']['id'];
$assessIdUser2     = (int)$b2Resp['assessment']['id'];

// User 2 cannot generate bulletin from User 1's assessment
[$isoGenCode, $_] = $bulletinSvc->generate($assessIdToKeep, 2);
assertEq($isoGenCode, 403, 'User 2 blocked from generating bulletin on User 1 assessment');

// User 1 generates bulletin for Run 2 (to be declined)
[$g2Code, $g2Resp] = $bulletinSvc->generate($assessIdToDecline, 1);
assertEq($g2Code, 201, 'Bulletin generated for User 1 Run 2');
assertEq(count($g2Resp['bulletin']['citations']), 1, 'Generated bulletin includes traceable RAG citation');
assertEq($g2Resp['bulletin']['citations'][0]['chunk_code'], 'D99-CH001', 'Citation points to approved chunk');
$bidDecline = (int)$g2Resp['bulletin']['id'];

// Decline deletes ONLY Run 2 telemetry + assessment + bulletin, keeping Run 1 and User 2 intact!
[$decCode, $_] = $bulletinSvc->decline($bidDecline, 1);
assertEq($decCode, 200, 'Bulletin declined');
assertEq((int)$pdo->query("SELECT COUNT(*) FROM telemetry WHERE owner_id = 1 AND run_id = 'run-user1-decline'")->fetchColumn(), 0, 'Declined run telemetry deleted');
assertEq((int)$pdo->query("SELECT COUNT(*) FROM telemetry WHERE owner_id = 1 AND run_id = 'run-user1-keep'")->fetchColumn(), 3, 'Other run telemetry of same user preserved');
assertEq((int)$pdo->query("SELECT COUNT(*) FROM telemetry WHERE owner_id = 2 AND run_id = 'run-user2-iso'")->fetchColumn(), 3, 'Other user telemetry preserved');
assertEq((int)$pdo->query("SELECT COUNT(*) FROM audit_logs WHERE entity_type = 'bulletin' AND entity_id = '{$bidDecline}'")->fetchColumn(), 0, 'Declined bulletin audit entries removed');

// Accept flow + concurrency + 24h expiry from creation
[$g1Code, $g1Resp] = $bulletinSvc->generate($assessIdToKeep, 1);
assertEq($g1Code, 201, 'Bulletin generated for Run 1');
$bidKeep = (int)$g1Resp['bulletin']['id'];

// Wrong version -> 409 conflict
[$accConflict, $_] = $bulletinSvc->accept($bidKeep, 1, 99);
assertEq($accConflict, 409, 'Accept rejects stale version with 409');

// Correct accept -> 200 and preserves created-based expires_at
[$accOk, $accResp] = $bulletinSvc->accept($bidKeep, 1, 1);
assertEq($accOk, 200, 'Accept succeeds');
assertEq($accResp['bulletin']['status'], 'ACCEPTED', 'Status becomes ACCEPTED');

// Expired bulletin cannot be accepted
[$gExpCode, $gExpResp] = $bulletinSvc->generate($assessIdUser2, 2);
assertEq($gExpCode, 201, 'User 2 bulletin generated');
$bidExp = (int)$gExpResp['bulletin']['id'];
$pdo->exec("UPDATE bulletins SET expires_at = '2020-01-01 00:00:00' WHERE id = {$bidExp}");
[$accExpCode, $_] = $bulletinSvc->accept($bidExp, 2, 1);
assertEq($accExpCode, 409, 'Expired bulletin (>24h from creation) cannot be accepted');

// =========================================================================
// 6. AI Quota concurrency/limit test
// =========================================================================
putenv('AI_QUOTA_HOURLY_USER=2');
// User 1 already generated 2 bulletins in this hour -> 3rd must be blocked with 429
[$qCode, $qResp] = $bulletinSvc->generate($assessIdToKeep, 1);
assertEq($qCode, 429, 'AI hourly user quota enforces limit (429)');
putenv('AI_QUOTA_HOURLY_USER=5');

// =========================================================================
// 7. Risk Engine persistence failure causes atomic rollback
// =========================================================================
$pdoFail = createIsolatedSqliteDb();
$pdoFail->exec("DROP TABLE risk_assessments"); // Force RiskEngine::persistAssessment to fail
$telemetryFail = new TelemetryService($pdoFail);
[$failCode, $failResp] = $telemetryFail->ingest([
    'schema_version' => '1.0',
    'run_id' => 'run-rollback-001',
    'measurement_id' => '99999999-9999-4999-8999-999999999999',
    'station_id' => 'STATION-01',
    'sensor_id' => 'SENSOR-RAIN-01',
    'sensor_type' => 'rain',
    'measured_at' => $nowIso,
    'sequence' => 1,
    'simulation' => true,
    'measurements' => ['rain_rate_mm_h' => 10.0],
], 'simulator_user:1', 1);
assertEq($failCode, 500, 'Telemetry returns 500 when RiskEngine persistence fails');
assertEq((int)$pdoFail->query("SELECT COUNT(*) FROM telemetry")->fetchColumn(), 0, 'Telemetry rolled back atomically on RiskEngine failure');

echo "\nResultado: {$passed} asserções passaram, {$failed} falharam.\n";
exit($failed > 0 ? 1 : 0);
